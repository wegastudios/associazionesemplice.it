<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Risorse\Contracts\ReservationTickets;
use App\Modules\Risorse\Contracts\ResourceEntries;
use App\Modules\Risorse\Contracts\ResourceError;
use App\Modules\Risorse\Models\Reservation;
use App\Modules\Risorse\Models\Resource;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Ingresso con il QR delle prenotazioni di una risorsa (dal plugin, Resources::check_in e ResourceGate::state): solo
 * prenotazioni di una persona dell'anagrafica, di una risorsa con la scelta accesa; dalla mezz'ora prima dell'inizio
 * alla fine, una volta sola. Togliere l'ingresso registrato per sbaglio si può sempre.
 *
 * @phpstan-import-type Entry from ResourceEntries
 */
final readonly class ResourceEntryService implements ResourceEntries
{
    /** Minuti prima dell'inizio da cui l'ingresso vale (come il plugin). */
    private const EARLY_MINUTES = 30;

    public function __construct(private DatabaseManager $db, private AuditLog $audit) {}

    public function lookup(string $code, ?DateTimeImmutable $now = null): array
    {
        $id = ReservationTickets::reservationOf($code);
        $r = $id === null ? null : Reservation::query()->find($id);
        $res = $r instanceof Reservation ? Resource::query()->find($r->resource_id) : null;
        if (! $r instanceof Reservation || ! $res instanceof Resource || $r->kind !== 'booking' || $r->person_id === null) {
            throw new ResourceError('Codice non valido.');
        }
        $person = $this->db->connection()->table('app.people')->where('id', $r->person_id)->first(['first_name', 'last_name']);
        $name = $person === null ? '' : trim((is_string($person->last_name ?? null) ? $person->last_name : '').' '.(is_string($person->first_name ?? null) ? $person->first_name : ''));
        $now ??= now('Europe/Rome')->toDateTimeImmutable();
        $start = substr($r->starts_at, 0, 16);
        $end = $r->ends_at === null ? substr($r->starts_at, 0, 10).' 23:59' : substr($r->ends_at, 0, 16);
        $reason = self::reason($r, $res, $start, $end, $now);

        return [
            'booking_id' => $r->id, 'person_id' => $r->person_id, 'person' => $name, 'activity_id' => $res->id, 'activity' => $res->name,
            'date' => substr($start, 0, 10), 'start' => substr($start, 11, 5), 'end' => $r->ends_at === null ? null : substr($end, 11, 5),
            'location' => null, 'valid' => $reason === null, 'reason' => $reason, 'entered' => $r->checked_in_at !== null,
        ];
    }

    public function register(string $code, bool $undo, ?string $userId, ?DateTimeImmutable $now = null): array
    {
        $e = $this->lookup($code, $now);
        if ($undo) {
            Reservation::query()->whereKey($e['booking_id'])->update(['checked_in_at' => null, 'checked_in_by' => null]);
            $this->audit->record('reservation.check_in_undone', 'app.resources', $e['activity_id'], ['reservation' => $e['booking_id']]);

            return $this->lookup($code, $now);
        }
        if (! $e['valid']) {
            throw new ResourceError((string) $e['reason']);
        }
        if ($e['entered']) {
            throw new ResourceError('L\'ingresso è già stato registrato.');
        }
        $at = ($now ?? now('Europe/Rome')->toDateTimeImmutable())->format(DATE_ATOM);
        // Una volta sola anche con due letture insieme: si scrive solo se l'ingresso non c'è ancora.
        $done = Reservation::query()->whereKey($e['booking_id'])->whereNull('checked_in_at')->update(['checked_in_at' => $at, 'checked_in_by' => $userId]);
        if ($done === 0) {
            throw new ResourceError('L\'ingresso è già stato registrato.');
        }
        $this->audit->record('reservation.checked_in', 'app.resources', $e['activity_id'], ['reservation' => $e['booking_id']]);

        return $this->lookup($code, $now);
    }

    private static function reason(Reservation $r, Resource $res, string $start, string $end, DateTimeImmutable $now): ?string
    {
        if ($r->status !== 'booked') {
            return 'La prenotazione è annullata.';
        }
        if (! $res->entry_qr) {
            return 'Per questa risorsa l\'ingresso con il QR non è attivo.';
        }
        $at = $now->format('Y-m-d H:i');
        $from = (new DateTimeImmutable($start))->modify('-'.self::EARLY_MINUTES.' minutes')->format('Y-m-d H:i');
        if ($at < $from) {
            return 'È presto: l\'ingresso vale dalle '.substr($from, 11, 5).' del '.date('d/m/Y', (int) strtotime($from)).'.';
        }
        if ($at > $end) {
            return 'La prenotazione è finita: l\'ingresso non si può più registrare.';
        }

        return null;
    }
}
