<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\BookingTickets;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Risorse\Contracts\ReservationTickets;
use App\Modules\Risorse\Contracts\ResourceEntries;
use App\Modules\Risorse\Contracts\ResourceError;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Ingresso alle date con il biglietto QR (dal plugin): la segreteria legge il codice e registra l'ingresso, che vale come
 * presenza. Vale dalla mezz'ora prima dell'inizio alla fine della data (senza orari, tutto il giorno); una prenotazione
 * annullata o una data annullata non entra. L'ingresso si può togliere se registrato per sbaglio.
 *
 * @phpstan-type Ticket array{booking_id: string, person_id: string, person: string, activity_id: string, activity: string, date: string, start: string|null, end: string|null, location: string|null, valid: bool, reason: string|null, entered: bool}
 */
final readonly class EntryService
{
    /** Minuti prima dell'inizio da cui l'ingresso è aperto. */
    public const OPENS_BEFORE = 30;

    public function __construct(private DatabaseManager $db, private OrgContext $context, private AttendanceService $attendance, private SessionService $sessions, private ActivityService $activities, private ResourceEntries $resourceEntries) {}

    /**
     * @return Ticket
     *
     * @throws ActivityError
     */
    public function lookup(string $code, ?DateTimeImmutable $now = null): array
    {
        if (ReservationTickets::looksLike($code)) {
            // QR d'ingresso di una prenotazione di risorsa: la stessa pagina, la regola è del modulo Risorse.
            try {
                return $this->resourceEntries->lookup($code, $now);
            } catch (ResourceError $e) {
                throw new ActivityError($e->getMessage());
            }
        }
        $id = BookingTickets::bookingOf($code);
        $r = $id === null ? null : $this->connection()->table('app.session_bookings as b')
            ->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->join('app.people as p', 'p.id', '=', 'b.person_id')->where('b.id', $id)
            ->first(['b.id', 'b.status', 'b.transferred_to', 'b.person_id', 'p.first_name', 'p.last_name', 's.activity_id', 's.session_date', 's.end_date', 's.start_time', 's.end_time', 's.location', 's.cancelled_at', 'a.name']);
        if ($r === null) {
            throw new ActivityError('Codice non valido.');
        }
        $now ??= now('Europe/Rome')->toDateTimeImmutable();
        $first = substr(self::str($r->session_date), 0, 10);
        $last = is_string($r->end_date ?? null) ? substr($r->end_date, 0, 10) : $first;
        $start = is_string($r->start_time ?? null) ? $r->start_time : null;
        $end = is_string($r->end_time ?? null) ? $r->end_time : null;
        $reason = is_string($r->transferred_to ?? null) ? 'Il posto è stato ceduto a un\'altra persona: questo biglietto non vale più.' : $this->reason($r->status === 'booked', $r->cancelled_at === null, $first, $last, $start, $end, $now);
        $today = $now->format('Y-m-d');
        $entered = $this->connection()->table('app.attendance')->where('activity_id', $r->activity_id)->where('lesson_date', $today)->where('person_id', $r->person_id)->where('present', true)->exists();

        return [
            'booking_id' => self::str($r->id), 'person_id' => self::str($r->person_id), 'person' => trim(self::str($r->last_name).' '.self::str($r->first_name)),
            'activity_id' => self::str($r->activity_id), 'activity' => self::str($r->name), 'date' => $first, 'start' => $start, 'end' => $end,
            'location' => is_string($r->location ?? null) ? $r->location : null, 'valid' => $reason === null, 'reason' => $reason, 'entered' => $entered,
        ];
    }

    /**
     * Registra l'ingresso (o lo toglie) e dice com'è andata.
     *
     * @return Ticket
     *
     * @throws ActivityError
     */
    public function register(string $code, bool $undo, ?string $userId, ?DateTimeImmutable $now = null): array
    {
        if (ReservationTickets::looksLike($code)) {
            try {
                return $this->resourceEntries->register($code, $undo, $userId, $now);
            } catch (ResourceError $e) {
                throw new ActivityError($e->getMessage());
            }
        }
        $t = $this->lookup($code, $now);
        if (! $t['valid']) {
            throw new ActivityError((string) $t['reason']);
        }
        $today = ($now ?? now('Europe/Rome')->toDateTimeImmutable())->format('Y-m-d');
        if ($undo === false && $t['entered']) {
            throw new ActivityError('L\'ingresso è già stato registrato.');
        }
        $this->attendance->markOne($t['activity_id'], $today, $t['person_id'], ! $undo, $userId);

        return $this->lookup($code, $now);
    }

    /**
     * Le date di oggi a cui si può entrare sul posto (eventi con prenotazioni, non annullati né archiviati).
     *
     * @return list<array{id: string, label: string, free: int|null}>
     */
    public function todaySessions(?DateTimeImmutable $now = null): array
    {
        $today = ($now ?? now('Europe/Rome')->toDateTimeImmutable())->format('Y-m-d');
        $rows = $this->connection()->table('app.activity_sessions as s')->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->where('a.kind', 'recurring')->whereNull('a.archived_at')->whereNull('s.cancelled_at')
            ->where('s.session_date', '<=', $today)->whereRaw('coalesce(s.end_date, s.session_date) >= ?', [$today])
            ->orderBy('s.start_time')->orderBy('a.name')->limit(50)->get(['s.id', 's.start_time', 's.capacity', 'a.name']);
        $out = [];
        foreach ($rows as $r) {
            $id = self::str($r->id);
            $taken = (int) $this->connection()->table('app.session_bookings')->where('session_id', $id)->where('status', 'booked')->whereNull('declined_at')->count();
            $cap = is_numeric($r->capacity ?? null) ? (int) $r->capacity : null;
            $out[] = ['id' => $id, 'label' => self::str($r->name).(is_string($r->start_time ?? null) ? ' · '.$r->start_time : ''), 'free' => $cap === null ? null : max(0, $cap - $taken)];
        }

        return $out;
    }

    /**
     * Ingresso sul posto: chi si presenta senza prenotare viene prenotato (solo se c'è posto), paga quanto dovuto sul conto
     * scelto e il suo ingresso è registrato. Tutto in un colpo solo: se i posti sono finiti o l'incasso non riesce non resta
     * scritto nulla. Solo nel giorno della data.
     *
     * @return array{person: string, activity: string, activity_id: string, paid: int, receipt: string|null}
     *
     * @throws ActivityError
     */
    public function walkIn(string $sessionId, string $personId, string $accountId, ?string $userId, ?DateTimeImmutable $now = null): array
    {
        $today = ($now ?? now('Europe/Rome')->toDateTimeImmutable())->format('Y-m-d');
        $s = $this->sessions->session($sessionId);
        $first = $s->session_date->format('Y-m-d');
        $last = ($s->end_date ?? $s->session_date)->format('Y-m-d');
        if ($s->cancelled_at !== null) {
            throw new ActivityError('Questa data è annullata.');
        }
        if ($today < $first || $today > $last) {
            throw new ActivityError('L\'ingresso sul posto si fa solo nel giorno della data.');
        }

        return $this->connection()->transaction(function () use ($s, $personId, $accountId, $userId, $today): array {
            $b = $this->sessions->book($s->id, $personId, null, false, $userId);
            $due = max(0, $b->fee_due_cents - ($this->sessions->settled([$b->id])[$b->id] ?? 0));
            $receipt = $due > 0 ? $this->sessions->collect($b->id, $accountId, $today, null, null) : null;
            $this->attendance->markOne($s->activity_id, $today, $personId, true, $userId);
            $name = $this->sessions->participantLabel($b);

            return ['person' => $name, 'activity' => $this->activities->find($s->activity_id)->name, 'activity_id' => $s->activity_id, 'paid' => $due, 'receipt' => $receipt];
        });
    }

    private function reason(bool $booked, bool $sessionOpen, string $first, string $last, ?string $start, ?string $end, DateTimeImmutable $now): ?string
    {
        if (! $booked) {
            return 'La prenotazione è annullata.';
        }
        if (! $sessionOpen) {
            return 'La data è stata annullata.';
        }
        $today = $now->format('Y-m-d');
        if ($today < $first) {
            return 'Non è ancora il giorno: l\'ingresso si registra dal '.date('d/m/Y', (int) strtotime($first)).'.';
        }
        if ($today > $last) {
            return 'La data è passata: l\'ingresso non si può più registrare.';
        }
        if ($first === $last) {
            $time = $now->format('H:i');
            if ($start !== null && $time < self::minus($start, self::OPENS_BEFORE)) {
                return 'È presto: l\'ingresso si apre alle '.self::minus($start, self::OPENS_BEFORE).'.';
            }
            if ($end !== null && $time > $end) {
                return 'L\'evento è finito alle '.$end.'.';
            }
        }

        return null;
    }

    private static function minus(string $hhmm, int $minutes): string
    {
        $m = max(0, ((int) substr($hhmm, 0, 2)) * 60 + (int) substr($hhmm, 3, 2) - $minutes);

        return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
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
