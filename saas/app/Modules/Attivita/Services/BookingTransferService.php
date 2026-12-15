<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Rules\CancelPolicy;
use App\Modules\Attivita\Rules\Pricing;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\Suspensions;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * «Cedi il posto» (dal plugin, ActivityService::transfer_booking): la prenotazione, con quanto già pagato, passa a un'altra
 * persona. Il contributo è quello della persona nuova: se è più alto resta da pagare la differenza, se è più basso non c'è
 * rimborso. I posti occupati non cambiano, quindi la lista d'attesa non si muove.
 *
 * Chi riceve il posto ha una prenotazione sua: il biglietto QR di chi cede non vale più. Quella ceduta resta annullata, con
 * transferred_to. Gli incassi contano per la prenotazione nuova e, se cambia chi paga, passano a lui anche in prima nota.
 */
final readonly class BookingTransferService
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private SessionService $sessions,
        private ActivityService $activities,
        private BookingHolds $holds,
        private Ledger $ledger,
        private AuditLog $audit,
    ) {}

    /**
     * La segreteria cede il posto a chiunque, anche a evento iniziato. Se il posto l'aveva prenotato (e lo paga) un altro socio,
     * il pagante resta lui.
     *
     * @throws ActivityError|LedgerError
     */
    public function byStaff(string $bookingId, string $toPersonId, ?string $userId): SessionBooking
    {
        return $this->transfer($bookingId, $toPersonId, false, null, $userId);
    }

    /**
     * Dall'area soci, fino all'inizio: $actorId è chi è entrato. Il contributo è di chi riceve il posto se è lui stesso, altrimenti
     * di chi lo cede, come quando si prenota per altri. I permessi su chi cede e chi riceve li controlla chi chiama.
     *
     * @throws ActivityError|LedgerError
     */
    public function byMember(string $bookingId, string $toPersonId, string $actorId): SessionBooking
    {
        return $this->transfer($bookingId, $toPersonId, true, $actorId, null);
    }

    /**
     * Controlli che non dipendono da chi riceve il posto.
     *
     * @throws ActivityError
     */
    public function assertTransferable(SessionBooking $b, bool $enforceTime): void
    {
        $s = $this->sessions->session($b->session_id);
        if ($s->cancelled_at !== null) {
            throw new ActivityError('Questa data non è più disponibile.');
        }
        if ($this->activities->find($s->activity_id)->archived_at !== null) {
            throw new ActivityError('L\'attività è archiviata.');
        }
        if ($b->status !== 'booked') {
            throw new ActivityError('La prenotazione da cambiare non è attiva.');
        }
        if ($b->package_entries > 1) {
            throw new ActivityError('Con questa prenotazione è stato preso un pacchetto di ingressi: il posto non si può cedere.');
        }
        $day = $s->session_date->format('Y-m-d');
        if ($enforceTime && ! CancelPolicy::canTransfer($day, $s->start_time, now('Europe/Rome')->toDateTimeImmutable())) {
            throw new ActivityError('L\'evento è già iniziato: non si può più cedere il posto.');
        }
        if ($this->connection()->table('app.attendance')->where('activity_id', $s->activity_id)->where('person_id', $b->person_id)->where('present', true)
            ->whereBetween('lesson_date', [$day, ($s->end_date ?? $s->session_date)->format('Y-m-d')])->exists()) {
            throw new ActivityError('La presenza è già registrata: il posto non si può più cedere.');
        }
        if ($this->holds->onlineOpen($b->id)) {
            throw new ActivityError('C\'è un pagamento online in corso per questo posto: riprova tra mezz\'ora.');
        }
    }

    /** Quanto manca da pagare per una prenotazione, in centesimi. */
    public function remaining(SessionBooking $b): int
    {
        return Pricing::remaining($b->fee_due_cents, $this->sessions->settled([$b->id])[$b->id] ?? 0);
    }

    /** @param  string|null  $actorId  il socio che cede dall'area soci; null per la segreteria */
    private function transfer(string $bookingId, string $toPersonId, bool $enforceTime, ?string $actorId, ?string $userId): SessionBooking
    {
        $sessionId = $this->sessions->booking($bookingId)->session_id;
        if (app(Suspensions::class)->isSuspended($toPersonId)) {
            throw new ActivityError('Il socio è sospeso: va riattivato dalla sua scheda prima di prenotarlo.');
        }

        return $this->connection()->transaction(function () use ($bookingId, $sessionId, $toPersonId, $enforceTime, $actorId, $userId): SessionBooking {
            // La data e le due prenotazioni bloccate finché la transazione non finisce: due cessioni insieme non passano entrambe.
            $this->connection()->table('app.activity_sessions')->where('id', $sessionId)->lockForUpdate()->first(['id']);
            $from = SessionBooking::query()->whereKey($bookingId)->lockForUpdate()->first();
            if ($from === null || $from->session_id !== $sessionId) {
                throw new ActivityError('La prenotazione da cambiare non è attiva.');
            }
            $this->assertTransferable($from, $enforceTime);
            if ($from->person_id === $toPersonId) {
                throw new ActivityError('Scegli una persona diversa.');
            }
            $giver = $this->person($from->person_id) ?? throw new ActivityError('Persona non trovata.');
            $taker = $this->person($toPersonId) ?? throw new ActivityError('Persona non trovata.');
            if ($taker['type'] === MemberType::Guardian->value) {
                throw new ActivityError('Un genitore o tutore non socio non partecipa alle attività: prenota il minore.');
            }

            if ($actorId !== null) {
                $payer = $actorId === $toPersonId ? null : $actorId;
            } else {
                $payer = in_array($from->booked_by, [$from->person_id, $toPersonId], true) ? null : $from->booked_by;
            }
            $debtor = $payer ?? $toPersonId;
            $existing = SessionBooking::query()->where('session_id', $sessionId)->where('person_id', $toPersonId)->lockForUpdate()->first();
            if ($existing?->status === 'booked') {
                throw new ActivityError($taker['first'].' ha già una prenotazione per questa data.');
            }
            if ($existing !== null && $existing->debtor() !== $debtor && ($this->sessions->settled([$existing->id])[$existing->id] ?? 0) > 0) {
                throw new ActivityError($taker['first'].': per questa data c\'è una prenotazione precedente da sistemare: scrivi alla segreteria.');
            }

            $from->status = 'cancelled';
            $from->cancelled_at = now()->toImmutable();
            $from->transferred_to = $toPersonId;
            $from->save();

            $s = $this->sessions->session($sessionId);
            $activity = $this->activities->find($s->activity_id);
            $to = $existing ?? new SessionBooking(['session_id' => $sessionId, 'person_id' => $toPersonId]);
            $to->fill(['status' => 'booked', 'fee_due_cents' => $this->sessions->previewFee($activity, $taker['type'] === MemberType::Guest->value),
                'price_list' => null, 'package_entries' => 0, 'package_of' => null, 'created_by' => $userId, 'booked_by' => $payer]);
            $to->cancelled_at = null;
            $to->declined_at = null;
            // Il pagante resta lo stesso: vale la conferma già data. Altrimenti, se serve, la persona nuova conferma o si toglie.
            $to->confirmed_at = $actorId === null && $payer !== null ? $from->confirmed_at : null;
            $to->transferred_to = null;
            if ($existing !== null) {
                $to->setAttribute('created_at', now()); // le ore per pagare partono da adesso, non dalla vecchia prenotazione annullata
            }
            $to->save();

            $transactions = array_keys($this->sessions->paymentLinks([$from->id]));
            if ($transactions !== []) {
                $this->sessions->movePayments($transactions, $to->id);
                $this->ledger->reassignIncomePerson($transactions, $debtor, '[posto ceduto da '.$giver['name'].' a '.$taker['name'].']');
            }
            $this->connection()->table('app.session_waitlist')->where('session_id', $sessionId)->where('person_id', $toPersonId)->where('status', 'waiting')
                ->update(['status' => 'promoted', 'resolved_at' => now()]);
            $this->audit->record('booking.transferred', 'app.activities', $activity->id, ['session' => $sessionId, 'from' => $from->person_id, 'to' => $toPersonId,
                'booking' => $to->id, 'payer' => $payer, 'member' => $actorId !== null, 'by' => $userId ?? $actorId]);

            return $to;
        });
    }

    /** @return array{first: string, name: string, type: string}|null */
    private function person(string $id): ?array
    {
        $p = Str::isUuid($id) ? $this->connection()->table('app.people')->where('id', $id)->whereNull('deleted_at')->first(['first_name', 'last_name', 'type']) : null;
        if ($p === null) {
            return null;
        }
        $v = get_object_vars($p);
        $first = is_string($v['first_name'] ?? null) ? $v['first_name'] : '';

        return ['first' => $first, 'name' => trim($first.' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : '')), 'type' => is_string($v['type'] ?? null) ? $v['type'] : ''];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
