<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgTexts;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Posto liberato se non si paga (dall'Holds del plugin). Per gli eventi con le ore di tolleranza (hold_hours), chi ha
 * prenotato una data con i posti limitati e un contributo e non ha versato nulla entro quelle ore perde il posto, che passa
 * al primo della lista d'attesa. Non si libera mai un posto già pagato (anche in parte), con un pagamento online in corso,
 * con l'ingresso registrato o per una data passata. Chi ha prenotato riceve un'email con il motivo.
 */
final readonly class BookingHolds
{
    /** Minuti in cui un pagamento online avviato si considera ancora in corso (come gli annullamenti). */
    private const CHECKOUT_MINUTES = 30;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Features $features,
        private SessionService $sessions,
        private AuditLog $audit,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::BookingHolds);
    }

    /**
     * Libera i posti scaduti dell'associazione corrente.
     *
     * @return int prenotazioni liberate (con $dry solo contate)
     */
    public function release(bool $dry = false): int
    {
        $c = $this->connection();
        $today = now('Europe/Rome')->toDateString();
        $rows = $c->table('app.session_bookings as b')
            ->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->where('b.status', 'booked')->where('b.fee_due_cents', '>', 0)
            ->whereNull('s.cancelled_at')->whereNotNull('s.capacity')->where('s.session_date', '>=', $today)
            ->whereNotNull('a.hold_hours')
            ->whereRaw('b.created_at <= ?::timestamptz - make_interval(hours => a.hold_hours)', [now()->toIso8601String()])
            ->orderBy('b.created_at')
            ->get(['b.id', 'b.person_id', 'b.booked_by', 'b.session_id', 's.session_date', 's.activity_id', 'a.name', 'a.hold_hours']);
        $ids = array_values(array_filter($rows->pluck('id')->all(), 'is_string'));
        $paid = $this->sessions->settled($ids);
        $n = 0;
        foreach ($rows as $r) {
            $id = is_string($r->id ?? null) ? $r->id : '';
            $personId = is_string($r->person_id ?? null) ? $r->person_id : '';
            $activityId = is_string($r->activity_id ?? null) ? $r->activity_id : '';
            $date = is_string($r->session_date ?? null) ? substr($r->session_date, 0, 10) : '';
            if ($id === '' || ($paid[$id] ?? 0) > 0 || $this->onlineOpen($id) || $this->checkedIn($activityId, $date, $personId)) {
                continue; // ha già versato (anche in parte), sta pagando online o è già entrato: il posto resta
            }
            $n++;
            if ($dry) {
                continue;
            }
            try {
                $this->sessions->cancelBooking($id); // libera il posto e fa entrare il primo della lista d'attesa
            } catch (ActivityError) {
                $n--;

                continue;
            }
            $hours = is_numeric($r->hold_hours ?? null) ? (int) $r->hold_hours : 0;
            $this->audit->record('booking.released', 'app.activities', $activityId, ['session' => is_string($r->session_id ?? null) ? $r->session_id : '', 'person_id' => $personId, 'hours' => $hours]);
            $payer = is_string($r->booked_by ?? null) && $r->booked_by !== $personId ? $r->booked_by : null;
            $this->mail($personId, $payer, is_string($r->name ?? null) ? $r->name : '', $date, $hours);
        }

        return $n;
    }

    /** Un pagamento online avviato da poco e non ancora concluso per questa prenotazione. */
    public function onlineOpen(string $bookingId): bool
    {
        return $this->connection()->table('app.online_payments')->whereIn('status', ['created', 'pending'])
            ->where('created_at', '>', now()->subMinutes(self::CHECKOUT_MINUTES))
            ->where(static fn (QueryBuilder $w) => $w->whereRaw('items::text LIKE ?', ['%"b:'.$bookingId.'"%']))->exists();
    }

    private function checkedIn(string $activityId, string $date, string $personId): bool
    {
        return $this->connection()->table('app.attendance')->where('activity_id', $activityId)->where('lesson_date', $date)
            ->where('person_id', $personId)->where('present', true)->exists();
    }

    /** A chi ha prenotato il motivo; a chi era stato prenotato da un altro solo che il posto non c'è più (come il plugin). */
    private function mail(string $personId, ?string $payerId, string $activity, string $date, int $hours): void
    {
        ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
        $person = $this->person($personId);
        $what = '«'.$activity.'» del '.($date === '' ? '' : date('d/m/Y', (int) strtotime($date)));
        $within = $hours === 1 ? '1 ora' : $hours.' ore';
        $subject = OrgTexts::say('Posto liberato: {attivita}', ['attivita' => $activity]);
        if ($payerId !== null) {
            $payer = $this->person($payerId);
            $this->send($payer, $subject, OrgTexts::say('il posto che hai prenotato per {chi}, {cosa}, è stato liberato perché il contributo non è arrivato entro {entro} dalla prenotazione. Se hai già pagato, scrivi subito alla segreteria.', ['chi' => $person['name'] ?? 'un\'altra persona', 'cosa' => $what, 'entro' => $within]), $area, $org);
            $this->send($person, $subject, OrgTexts::say('la prenotazione fatta per te per {cosa} non è più valida. Se vuoi partecipare, puoi prenotare dall\'area soci (se ci sono ancora posti).', ['cosa' => $what]), $area, $org);

            return;
        }
        $this->send($person, $subject, OrgTexts::say('il tuo posto per {cosa} è stato liberato perché il contributo non è arrivato entro {entro} dalla prenotazione. Se hai già pagato, scrivi subito alla segreteria. Se vuoi partecipare, prenota di nuovo (se ci sono ancora posti) o mettiti in lista d\'attesa.', ['cosa' => $what, 'entro' => $within]), $area, $org);
    }

    /** @param  array{first_name: string, name: string, email: string}|null  $to */
    private function send(?array $to, string $subject, string $line, ?string $area, string $org): void
    {
        if ($to === null || filter_var($to['email'], FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        try {
            Notification::route('mail', $to['email'])->notify(new GroupBookingNotification($subject, 'Ciao '.$to['first_name'].',', [$line], $area, $org));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array{first_name: string, name: string, email: string}|null */
    private function person(string $id): ?array
    {
        $p = $this->connection()->table('app.people')->where('id', $id)->whereNull('anonymized_at')->first(['first_name', 'last_name', 'email']);
        if ($p === null) {
            return null;
        }
        $first = is_string($p->first_name ?? null) ? $p->first_name : '';

        return ['first_name' => $first, 'name' => trim($first.' '.(is_string($p->last_name ?? null) ? $p->last_name : '')), 'email' => is_string($p->email ?? null) ? $p->email : ''];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
