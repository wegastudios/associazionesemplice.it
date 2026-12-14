<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\BookingTickets;
use App\Modules\Attivita\Contracts\EventStaffDenied;
use App\Modules\Attivita\Contracts\EventStaffDesk;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\Suspensions;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

/**
 * Staff dell'evento (dal plugin: ActivityService::staff, add_staff, set_staff_cash, remove_staff, managed_activity_ids,
 * check_in e l'area volontari). La segreteria indica nella scheda di un evento con le date i soci che, oltre al
 * referente, lo gestiscono dall'area soci: vedono i prenotati e registrano gli ingressi; con «può incassare sul posto»
 * registrano anche l'ingresso di un socio arrivato senza prenotazione. Il referente può già fare tutto questo.
 * Nel registro solo identificativi e scelte, mai nomi o importi.
 *
 * @phpstan-import-type DeskSession from EventStaffDesk
 */
final readonly class EventStaffService implements EventStaffDesk
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Features $features,
        private AuditLog $audit,
        private ActivityService $activities,
        private SessionService $sessions,
        private AttendanceService $attendance,
        private EntryService $entries,
        private GuestInvites $invites,
        private Members $members,
        private Suspensions $suspensions,
        private Ledger $ledger,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::EventStaff);
    }

    // ---------- Gestionale: lo staff di un evento ----------

    /**
     * I soci dello staff dell'evento (oltre al referente).
     *
     * @return list<array{person_id: string, name: string, type: string, can_cash: bool}>
     */
    public function staff(string $activityId): array
    {
        $rows = $this->connection()->table('app.activity_staff as s')->join('app.people as p', 'p.id', '=', 's.person_id')
            ->where('s.activity_id', $activityId)->whereNull('p.deleted_at')->orderBy('p.last_name')->orderBy('p.first_name')
            ->get(['s.person_id', 's.can_cash', 'p.first_name', 'p.last_name', 'p.type']);
        $out = [];
        foreach ($rows as $r) {
            $type = MemberType::tryFrom(self::str($r->type ?? null));
            $out[] = ['person_id' => self::str($r->person_id ?? null), 'name' => trim(self::str($r->last_name ?? null).' '.self::str($r->first_name ?? null)),
                'type' => $type?->label() ?? '', 'can_cash' => (bool) ($r->can_cash ?? false)];
        }

        return $out;
    }

    /** @throws ActivityError */
    public function add(string $activityId, string $personId, bool $canCash): void
    {
        $a = $this->activities->find($activityId);
        if (! $a->kind->usesSessions()) {
            throw new ActivityError('I gestori si indicano per gli eventi con le date.');
        }
        $type = Str::isUuid($personId) ? $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->value('type') : null;
        if (! is_string($type) || MemberType::tryFrom($type)?->isMember() !== true) {
            throw new ActivityError('Può gestire un evento solo un socio o volontario (non un ospite).');
        }
        if ($a->instructor_person_id !== null && $a->instructor_person_id === $personId) {
            throw new ActivityError('È già il referente dell\'evento: ha già tutti i permessi.');
        }
        if ($this->connection()->table('app.activity_staff')->where('activity_id', $a->id)->where('person_id', $personId)->exists()) {
            throw new ActivityError('È già tra i gestori dell\'evento.');
        }
        $this->connection()->table('app.activity_staff')->insert([
            'org_id' => $this->context->require()->id, 'activity_id' => $a->id, 'person_id' => $personId, 'can_cash' => $canCash, 'created_at' => now(),
        ]);
        $this->audit->record('event_staff.added', 'app.activities', $a->id, ['person_id' => $personId, 'can_cash' => $canCash]);
    }

    /** @throws ActivityError */
    public function setCash(string $activityId, string $personId, bool $canCash): void
    {
        $n = Str::isUuid($activityId) && Str::isUuid($personId)
            ? $this->connection()->table('app.activity_staff')->where('activity_id', $activityId)->where('person_id', $personId)->update(['can_cash' => $canCash])
            : 0;
        if ($n === 0) {
            throw new ActivityError('Non è tra i gestori dell\'evento.');
        }
        $this->audit->record('event_staff.cash', 'app.activities', $activityId, ['person_id' => $personId, 'can_cash' => $canCash]);
    }

    public function remove(string $activityId, string $personId): void
    {
        $n = Str::isUuid($activityId) && Str::isUuid($personId)
            ? $this->connection()->table('app.activity_staff')->where('activity_id', $activityId)->where('person_id', $personId)->delete()
            : 0;
        if ($n > 0) {
            $this->audit->record('event_staff.removed', 'app.activities', $activityId, ['person_id' => $personId]);
        }
    }

    // ---------- Area soci: gli eventi che la persona gestisce ----------

    public function manages(string $personId): bool
    {
        return $this->enabled() && $this->actorOk($personId) && $this->managed($personId) !== [];
    }

    public function desk(string $personId, ?DateTimeImmutable $now = null): array
    {
        $managed = $this->allowed($personId);
        $today = ($now ?? now('Europe/Rome')->toDateTimeImmutable())->format('Y-m-d');
        $c = $this->connection();
        $day = $today;
        if (! $this->sessionsOn($managed, $today)->exists()) {
            // Oggi niente: il prossimo giorno con date, solo da guardare.
            $next = $c->table('app.activity_sessions')->whereIn('activity_id', array_keys($managed))->whereNull('cancelled_at')
                ->where('session_date', '>', $today)->min('session_date');
            if (! is_string($next)) {
                return ['day' => null, 'today' => false, 'sessions' => [], 'walk_in_people' => [], 'accounts' => []];
            }
            $day = substr($next, 0, 10);
        }
        $isToday = $day === $today;
        $rows = $this->sessionsOn($managed, $day)->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->orderBy('s.start_time')->orderBy('a.name')->limit(50)
            ->get(['s.id', 's.activity_id', 's.start_time', 's.end_time', 's.location', 's.capacity', 'a.name']);
        $sessions = [];
        $marks = [];
        foreach ($rows as $r) {
            $sessionId = self::str($r->id ?? null);
            $activityId = self::str($r->activity_id ?? null);
            $marks[$activityId] ??= $this->attendance->marks($activityId, $day);
            $sessions[] = $this->deskSession($r, $sessionId, $activityId, $marks[$activityId], $isToday && ($managed[$activityId] ?? false));
        }
        $walkIn = array_filter($sessions, static fn (array $s): bool => $s['can_walk_in']) !== [];

        return ['day' => $day, 'today' => $isToday, 'sessions' => $sessions, 'walk_in_people' => $walkIn ? $this->walkInPeople($today) : [], 'accounts' => $walkIn ? $this->ledger->cashAccounts() : []];
    }

    public function checkIn(string $personId, string $bookingId, bool $undo, ?DateTimeImmutable $now = null): array
    {
        $managed = $this->allowed($personId);
        $activityId = Str::isUuid($bookingId) ? $this->connection()->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->where('b.id', $bookingId)->value('s.activity_id') : null;
        if (! is_string($activityId) || ! array_key_exists($activityId, $managed)) {
            throw new EventStaffDenied;
        }
        // La stessa regola dell'ingresso con il biglietto: solo nel giorno della data, dalla mezz'ora prima alla fine.
        $t = $this->entries->register(BookingTickets::code($bookingId), $undo, null, $now);
        $this->audit->record($undo ? 'event_staff.checkin_undone' : 'event_staff.checkin', 'app.activities', $activityId, ['booking' => $bookingId]);

        return ['person' => $t['person'], 'invite' => $undo ? null : $this->invites->onEntry($t['activity_id'], $t['person_id'])];
    }

    public function walkIn(string $personId, string $sessionId, string $guestId, ?DateTimeImmutable $now = null, ?string $accountId = null): array
    {
        $managed = $this->allowed($personId);
        try {
            $s = $this->sessions->session($sessionId);
        } catch (ActivityError) {
            throw new EventStaffDenied;
        }
        if (($managed[$s->activity_id] ?? false) !== true) {
            throw new EventStaffDenied;
        }
        $today = ($now ?? now('Europe/Rome')->toDateTimeImmutable())->format('Y-m-d');
        if ($s->cancelled_at !== null) {
            throw new ActivityError('Questa data è annullata.');
        }
        if ($today < $s->session_date->format('Y-m-d') || $today > ($s->end_date ?? $s->session_date)->format('Y-m-d')) {
            throw new ActivityError('L\'ingresso sul posto si registra nel giorno dell\'evento.');
        }
        $p = Str::isUuid($guestId) ? $this->connection()->table('app.people')->where('id', $guestId)->whereNull('deleted_at')->first(['type', 'first_name', 'last_name']) : null;
        if ($p === null || MemberType::tryFrom(self::str($p->type ?? null))?->isMember() !== true) {
            throw new ActivityError('Sul posto lo staff registra solo i soci: gli ospiti li gestisce la segreteria.');
        }
        if (! $this->members->isActive($guestId, $today)) {
            throw new ActivityError('La tessera di '.trim(self::str($p->first_name ?? null).' '.self::str($p->last_name ?? null)).' non è valida: rinnova la quota dalla scheda del socio, poi riprova a prenotare.');
        }

        $method = null;
        if ($accountId !== null) {
            $method = $this->cashMethod($accountId) ?? throw new ActivityError('Scegli un conto di cassa o POS.');
        }
        $paid = $this->connection()->transaction(function () use ($s, $guestId, $today, $accountId, $method): int {
            $booking = SessionBooking::query()->where('session_id', $s->id)->where('person_id', $guestId)->where('status', 'booked')->first()
                ?? $this->sessions->book($s->id, $guestId); // se i posti sono finiti si ferma qui: non resta scritto nulla
            $this->attendance->markOne($s->activity_id, $today, $guestId, true, null);

            return $accountId === null || $method === null ? 0 : $this->collectDue($booking->id, $accountId, $method, $today);
        });
        $this->audit->record('event_staff.walk_in', 'app.activities', $s->activity_id, ['session' => $s->id, 'person_id' => $guestId]);

        // Come l'ingresso con il biglietto: cognome e nome.
        return ['person' => trim(self::str($p->last_name ?? null).' '.self::str($p->first_name ?? null)), 'invite' => $this->invites->onEntry($s->activity_id, $guestId), 'paid' => $paid];
    }

    public function collect(string $personId, string $bookingId, string $accountId, ?DateTimeImmutable $now = null): array
    {
        $managed = $this->allowed($personId);
        $row = Str::isUuid($bookingId) ? $this->connection()->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->where('b.id', $bookingId)->first(['s.activity_id', 's.session_date', 's.end_date', 's.cancelled_at', 'b.status']) : null;
        $activityId = $row === null ? '' : self::str($row->activity_id ?? null);
        if ($row === null || ($managed[$activityId] ?? false) !== true) {
            throw new EventStaffDenied; // solo il referente e lo staff che può incassare
        }
        $today = ($now ?? now('Europe/Rome')->toDateTimeImmutable())->format('Y-m-d');
        $first = substr(self::str($row->session_date ?? null), 0, 10);
        $last = is_string($row->end_date ?? null) ? substr($row->end_date, 0, 10) : $first;
        if (($row->status ?? null) !== 'booked' || ($row->cancelled_at ?? null) !== null) {
            throw new ActivityError('La prenotazione o la data è annullata.');
        }
        if ($today < $first || $today > $last) {
            throw new ActivityError('Sul posto si incassa nel giorno dell\'evento.');
        }
        $method = $this->cashMethod($accountId) ?? throw new ActivityError('Scegli un conto di cassa o POS.');
        $paid = $this->connection()->transaction(fn (): int => $this->collectDue($bookingId, $accountId, $method, $today));
        if ($paid === 0) {
            throw new ActivityError('Per questa prenotazione non c\'è nulla da incassare.');
        }

        return ['person' => $this->sessions->participantLabel($this->sessions->booking($bookingId)), 'paid' => $paid];
    }

    // ---------- Interni ----------

    /** Il metodo di pagamento di un conto di cassa (contanti) o POS; null se il conto non è tra quelli aperti. */
    private function cashMethod(string $accountId): ?PaymentMethod
    {
        foreach ($this->ledger->cashAccounts() as $a) {
            if ($a['id'] === $accountId) {
                return $a['kind'] === 'pos' ? PaymentMethod::Pos : PaymentMethod::Cash;
            }
        }

        return null;
    }

    /** Incassa quanto resta da pagare della prenotazione; 0 se non resta nulla. Nel registro né importi né dati personali. */
    private function collectDue(string $bookingId, string $accountId, PaymentMethod $method, string $today): int
    {
        $b = $this->sessions->booking($bookingId);
        $left = max(0, $b->fee_due_cents - ($this->sessions->paid([$b->id])[$b->id] ?? 0));
        if ($left === 0) {
            return 0;
        }
        $this->sessions->collect($b->id, $accountId, $today, $left, $method);
        $this->audit->record('event_staff.collected', 'app.session_bookings', $b->id, ['method' => $method->value]);

        return $left;
    }

    /**
     * Gli eventi che la persona gestisce, con il permesso dell'ingresso sul posto; se non ne gestisce nessuno (o la
     * funzione è spenta, o non è un socio in regola) la richiesta si ferma.
     *
     * @return array<string, bool> attività => può registrare l'ingresso sul posto
     *
     * @throws EventStaffDenied
     */
    private function allowed(string $personId): array
    {
        if (! $this->enabled() || ! $this->actorOk($personId)) {
            throw new EventStaffDenied;
        }
        $managed = $this->managed($personId);
        if ($managed === []) {
            throw new EventStaffDenied;
        }

        return $managed;
    }

    /** Chi agisce è un socio (fondatore, ordinario o volontario) ancora nell'associazione e non sospeso. */
    private function actorOk(string $personId): bool
    {
        if (! Str::isUuid($personId)) {
            return false;
        }
        $p = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('left_on')->first(['type']);

        return $p !== null && MemberType::tryFrom(self::str($p->type ?? null))?->isMember() === true && ! $this->suspensions->isSuspended($personId);
    }

    /**
     * Eventi con le date, non archiviati, di cui la persona è referente o nello staff.
     *
     * @return array<string, bool> attività => può registrare l'ingresso sul posto (il referente sempre)
     */
    private function managed(string $personId): array
    {
        $staff = [];
        foreach ($this->connection()->table('app.activity_staff')->where('person_id', $personId)->get(['activity_id', 'can_cash']) as $r) {
            $staff[self::str($r->activity_id ?? null)] = (bool) ($r->can_cash ?? false);
        }
        $rows = $this->connection()->table('app.activities')->where('kind', ActivityKind::Recurring->value)->whereNull('archived_at')
            ->where(static function (Builder $q) use ($personId, $staff): void {
                $q->where('instructor_person_id', $personId);
                if ($staff !== []) {
                    $q->orWhereIn('id', array_keys($staff));
                }
            })
            ->get(['id', 'instructor_person_id']);
        $out = [];
        foreach ($rows as $r) {
            $id = self::str($r->id ?? null);
            $out[$id] = ($r->instructor_person_id ?? null) === $personId || ($staff[$id] ?? false);
        }

        return $out;
    }

    /** @param  array<string, bool>  $managed */
    private function sessionsOn(array $managed, string $day): Builder
    {
        return $this->connection()->table('app.activity_sessions as s')->whereIn('s.activity_id', array_keys($managed))->whereNull('s.cancelled_at')
            ->where('s.session_date', '<=', $day)->whereRaw('coalesce(s.end_date, s.session_date) >= ?', [$day]);
    }

    /**
     * @param  array<string, bool>  $marks
     * @return DeskSession
     */
    private function deskSession(stdClass $r, string $sessionId, string $activityId, array $marks, bool $canWalkIn): array
    {
        $bookings = [];
        $counts = ['booked' => 0, 'present' => 0, 'unpaid' => 0, 'cancelled' => 0];
        foreach ($this->sessions->bookings($sessionId) as $b) {
            if (! $b['active']) {
                $counts['cancelled']++;

                continue;
            }
            $entered = $marks[$b['person_id']] ?? false;
            $left = max(0, $b['fee'] - $b['paid']);
            $counts['booked']++;
            $counts['present'] += $entered ? 1 : 0;
            $counts['unpaid'] += $left > 0 ? 1 : 0;
            $bookings[] = [
                'booking_id' => $b['id'], 'person_id' => $b['person_id'], 'name' => $b['name'], 'type' => $b['type'], 'entered' => $entered,
                'pay' => $b['fee'] <= 0 ? 'Gratuito' : ($left > 0 ? 'Da pagare '.Money::format($left) : 'Pagato'),
                'pay_state' => $b['fee'] <= 0 ? 'free' : ($left > 0 ? 'due' : 'paid'),
            ];
        }
        $capacity = is_numeric($r->capacity ?? null) ? (int) $r->capacity : null;

        return [
            'session_id' => $sessionId, 'activity_id' => $activityId, 'activity' => self::str($r->name ?? null),
            'start' => is_string($r->start_time ?? null) ? substr($r->start_time, 0, 5) : null, 'end' => is_string($r->end_time ?? null) ? substr($r->end_time, 0, 5) : null,
            'location' => is_string($r->location ?? null) ? $r->location : null, 'capacity' => $capacity,
            'free' => $capacity === null ? null : max(0, $capacity - $counts['booked']), 'can_walk_in' => $canWalkIn,
            'bookings' => $bookings, 'counts' => $counts,
        ];
    }

    /**
     * I soci con la tessera valida oggi, tra cui scegliere chi entra sul posto (come il plugin: solo soci).
     *
     * @return list<array{id: string, name: string}>
     */
    private function walkInPeople(string $today): array
    {
        $ids = $this->members->activeIds($today);
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->connection()->table('app.people')->whereIn('id', $chunk)->whereNull('deleted_at')->whereNull('left_on')
                ->whereIn('type', [MemberType::Founder->value, MemberType::Ordinary->value, MemberType::Volunteer->value])
                ->get(['id', 'first_name', 'last_name']) as $p) {
                $out[] = ['id' => self::str($p->id ?? null), 'name' => trim(self::str($p->last_name ?? null).' '.self::str($p->first_name ?? null))];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])));

        return $out;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
