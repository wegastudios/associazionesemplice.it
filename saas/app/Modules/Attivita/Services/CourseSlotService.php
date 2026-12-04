<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\CourseSlot;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Attivita\Rules\CourseSchedule;
use App\Modules\Attivita\Rules\CourseSlots;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Corsi a turno fisso (piano turni del 4/12/2026, PR 5; come CourseSlots del plugin 1.4.0). Il turno si sceglie all'iscrizione
 * (segreteria, o richiesta dall'area soci approvata) e vale ogni settimana da un giorno in poi; si cambia da un giorno in poi
 * (la riga di prima finisce il giorno prima). Un turno è di una persona o di un gruppo (slot_mode «single») oppure ha
 * slot_seats posti. Lezioni, presenze e contributi restano quelli del corso: il turno dice solo a che ora viene la persona.
 *
 * Con slot_book «weekly» (PR 6, come il turno settimanale del plugin) il turno non è fisso: l'iscritto lo prenota lezione per
 * lezione (riga con weekday 0 e lesson_date), dall'area soci o in segreteria, fino al giorno della lezione.
 */
final readonly class CourseSlotService
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private AuditLog $audit, private ActivityService $activities) {}

    /** Il corso è diviso in turni. */
    public static function on(Activity $a): bool
    {
        return $a->kind === ActivityKind::Course && $a->slot_minutes >= 5;
    }

    public static function mode(Activity $a): string
    {
        return $a->slot_book === CourseSlots::WEEKLY ? CourseSlots::WEEKLY : CourseSlots::FIXED;
    }

    /** Quanti stanno in un turno: 1 iscrizione (persona o gruppo), oppure i posti scelti. */
    public static function seats(Activity $a): int
    {
        return $a->slot_mode === 'seats' ? max(1, $a->slot_seats) : 1;
    }

    public static function fixed(Activity $a): bool
    {
        return self::on($a) && self::mode($a) === CourseSlots::FIXED;
    }

    /** @return list<array{day: int, start: string, end: string}> */
    public function choices(Activity $a, string $from): array
    {
        return self::on($a) ? CourseSlots::choices($a->schedule, $from, $a->slot_minutes) : [];
    }

    /**
     * I turni scelti da un giorno in poi con i posti liberi, per i moduli.
     *
     * @return list<array{key: string, label: string, left: int}>
     */
    public function options(Activity $a, string $from): array
    {
        $out = [];
        foreach ($this->choices($a, $from) as $c) {
            $out[] = ['key' => $c['day'].'|'.$c['start'], 'label' => CourseSlots::label($c['day'], $c['start'], $c['end']), 'left' => $this->fixedLeft($a, $c['day'], $c['start'], $from)];
        }

        return $out;
    }

    /** Il turno fisso è libero per questa persona (o il suo gruppo) dal giorno $from in poi. */
    public function fixedFree(Activity $a, int $day, string $start, string $from, string $personId, ?string $group = null): bool
    {
        $others = [];
        foreach ($this->fixedRows($a->id, $from) as $r) {
            if ($r->weekday !== $day || $r->slot_start !== $start || $r->person_id === $personId) {
                continue;
            }
            $others[self::seats($a) === 1 ? self::holder($r) : 'p'.$r->person_id] = true;
        }
        unset($others[$group !== null ? 'g'.$group : 'p'.$personId]); // il proprio gruppo non occupa il turno

        return count($others) < self::seats($a);
    }

    /** Posti liberi di un turno fisso dal giorno $from in poi (0 = occupato). */
    public function fixedLeft(Activity $a, int $day, string $start, string $from): int
    {
        $taken = [];
        foreach ($this->fixedRows($a->id, $from) as $r) {
            if ($r->weekday === $day && $r->slot_start === $start) {
                $taken[self::seats($a) === 1 ? self::holder($r) : 'p'.$r->person_id] = true;
            }
        }

        return max(0, self::seats($a) - count($taken));
    }

    /**
     * Assegna il turno fisso dal giorno $from: la riga di prima finisce il giorno prima (o si toglie se partiva da lì in poi).
     *
     * @throws ActivityError turno che non c'è o già occupato
     */
    public function assign(Activity $a, string $personId, int $day, string $start, string $from, ?string $group = null, ?string $by = null, ?string $userId = null): void
    {
        if (! self::fixed($a)) {
            throw new ActivityError('Il corso non ha turni fissi.');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1) {
            throw new ActivityError('Indica da quale giorno vale il turno.');
        }
        $ok = false;
        foreach ($this->choices($a, $from) as $c) {
            $ok = $ok || ($c['day'] === $day && $c['start'] === $start);
        }
        if (! $ok) {
            throw new ActivityError('Scegli uno dei turni del corso.');
        }
        if (! $this->fixedFree($a, $day, $start, $from, $personId, $group)) {
            throw new ActivityError('Il turno scelto è già occupato: scegline un altro.');
        }
        $this->closeFixed($a->id, $personId, $from);
        CourseSlot::query()->create(['activity_id' => $a->id, 'person_id' => $personId, 'weekday' => $day, 'slot_start' => $start, 'from_date' => $from,
            'group_key' => $group, 'booked_by' => $by, 'created_by' => $userId]);
        $this->audit->record('course.slot_assigned', 'app.activities', $a->id, ['person_id' => $personId, 'day' => $day, 'start' => $start, 'from' => $from]);
    }

    /** Il turno fisso di una persona che vale il giorno $date. */
    public function fixedOf(string $activityId, string $personId, string $date): ?CourseSlot
    {
        return CourseSlot::query()->where('activity_id', $activityId)->where('person_id', $personId)->where('weekday', '>', 0)->whereNull('voided_at')
            ->where('from_date', '<=', $date)->whereRaw('(until_date IS NULL OR until_date >= ?)', [$date])
            ->orderByDesc('from_date')->first();
    }

    /** Il prossimo turno fisso: quello che vale oggi o, se parte più avanti, il primo dopo. */
    public function fixedNext(string $activityId, string $personId): ?CourseSlot
    {
        $today = self::today();

        return $this->fixedOf($activityId, $personId, $today)
            ?? CourseSlot::query()->where('activity_id', $activityId)->where('person_id', $personId)->where('weekday', '>', 0)->whereNull('voided_at')
                ->where('from_date', '>', $today)->orderBy('from_date')->first();
    }

    /**
     * I prossimi turni fissi degli iscritti di un corso, per la scheda: person_id => «giovedì 10:30–11:00 (dal 05/03/2030)».
     *
     * @param  list<string>  $personIds
     * @return array<string, string>
     */
    public function nextLabels(Activity $a, array $personIds): array
    {
        $out = [];
        if (! self::fixed($a)) {
            return $out;
        }
        foreach ($personIds as $pid) {
            $r = $this->fixedNext($a->id, $pid);
            if ($r !== null && $r->from_date !== null) {
                $from = $r->from_date->format('Y-m-d');
                $out[$pid] = CourseSlots::label($r->weekday, $r->slot_start, CourseSlots::addMinutes($r->slot_start, $a->slot_minutes))
                    .($from > self::today() ? ' (dal '.$r->from_date->format('d/m/Y').')' : '');
            }
        }

        return $out;
    }

    /**
     * Il turno della persona in una lezione (null = nessun turno, o quel giorno il turno non c'è). In una lezione spostata il
     * turno resta lo stesso per posizione (il secondo turno resta il secondo), dall'ora di inizio nuova se c'è.
     *
     * @return array{start: string, end: string}|null
     */
    public function personSlot(Activity $a, string $personId, string $date): ?array
    {
        if (! self::on($a)) {
            return null;
        }
        $min = $a->slot_minutes;
        if (self::mode($a) === CourseSlots::WEEKLY) {
            $start = $this->bookedStart($a->id, $personId, $date);

            return $start === null ? null : ['start' => $start, 'end' => CourseSlots::addMinutes($start, $min)];
        }
        $move = LessonException::query()->where('activity_id', $a->id)->where('action', 'move')->where('new_date', $date)->first();
        $orig = $move !== null ? $move->lesson_date->format('Y-m-d') : $date;
        if ($move === null && LessonException::query()->where('activity_id', $a->id)->where('lesson_date', $date)->whereIn('action', ['cancel', 'move'])->exists()) {
            return null; // lezione annullata o spostata altrove
        }
        $row = $this->fixedOf($a->id, $personId, $orig);
        if ($row === null || $row->weekday !== (int) gmdate('N', (int) strtotime($orig.' 12:00:00 UTC'))) {
            return null; // il turno è di un giorno della settimana: negli altri giorni di lezione non c'è
        }
        $band = null;
        foreach (CourseSchedule::forDate($a->schedule, $orig) as $b) {
            if ($b['start'] <= $row->slot_start && $row->slot_start < $b['end']) {
                $band = $b;
            }
        }
        if ($band === null || ! in_array($row->slot_start, array_column(CourseSlots::split($band['start'], $band['end'], $min), 'start'), true)) {
            return null;
        }
        if ($move === null || ! is_string($move->new_start)) {
            return ['start' => $row->slot_start, 'end' => CourseSlots::addMinutes($row->slot_start, $min)];
        }
        $k = intdiv(CourseSlots::minutes($row->slot_start) - CourseSlots::minutes($band['start']), $min);
        $start = CourseSlots::addMinutes(substr($move->new_start, 0, 5), $k * $min);

        return ['start' => $start, 'end' => CourseSlots::addMinutes($start, $min)];
    }

    /**
     * I turni di una lezione (con l'orario della lezione spostata, se c'è); nessuno se quel giorno non c'è lezione.
     *
     * @return list<array{start: string, end: string}>
     */
    public function daySlots(Activity $a, string $date): array
    {
        if (! self::on($a) || $this->lessonDates($a, $date, $date) === []) {
            return [];
        }
        $out = [];
        foreach (LessonCalendar::times($a, [$date])[$date] ?? [] as $l) {
            $out = [...$out, ...CourseSlots::split($l['start'], $l['end'], $a->slot_minutes)];
        }

        return $out;
    }

    /**
     * Prenota il turno di una lezione (corsi con il turno da prenotare, PR 6). Una persona ha un turno per lezione:
     * prenotarne un altro cambia quello di prima. Serve l'iscrizione al corso in quel mese.
     *
     * @throws ActivityError
     */
    public function book(Activity $a, string $personId, string $date, string $start, ?string $group = null, ?string $by = null, ?string $userId = null): void
    {
        if (! self::on($a) || self::mode($a) !== CourseSlots::WEEKLY) {
            throw new ActivityError('Il corso non ha turni da prenotare.');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new ActivityError('Scegli la lezione.');
        }
        if ($date < self::today()) {
            throw new ActivityError('La lezione è già passata.');
        }
        $month = substr($date, 0, 7);
        if (! Enrollment::query()->where('activity_id', $a->id)->where('person_id', $personId)->where('start_month', '<=', $month)
            ->whereRaw('(end_month IS NULL OR end_month >= ?)', [$month])->exists()) {
            throw new ActivityError('Per prenotare il turno serve l\'iscrizione al corso in quel mese.');
        }
        if (! in_array($start, array_column($this->daySlots($a, $date), 'start'), true)) {
            throw new ActivityError('Quel giorno il corso non ha questo turno.');
        }
        $this->connection()->transaction(function () use ($a, $personId, $date, $start, $group, $by, $userId): void {
            // Il corso bloccato finché la transazione non finisce: due prenotazioni insieme non superano i posti.
            Activity::query()->whereKey($a->id)->lockForUpdate()->first(['id']);
            $held = [];
            foreach (CourseSlot::query()->where('activity_id', $a->id)->where('lesson_date', $date)->where('slot_start', $start)
                ->where('person_id', '<>', $personId)->whereNull('voided_at')->get() as $r) {
                $held[self::seats($a) === 1 ? self::holder($r) : 'p'.$r->person_id] = true;
            }
            unset($held[$group !== null ? 'g'.$group : 'p'.$personId]);
            if (count($held) >= self::seats($a)) {
                throw new ActivityError('Il turno scelto è già occupato: scegline un altro.');
            }
            CourseSlot::query()->where('activity_id', $a->id)->where('person_id', $personId)->where('lesson_date', $date)->whereNull('voided_at')
                ->update(['voided_at' => now()]);
            CourseSlot::query()->create(['activity_id' => $a->id, 'person_id' => $personId, 'weekday' => 0, 'lesson_date' => $date, 'slot_start' => $start,
                'group_key' => $group, 'booked_by' => $by, 'created_by' => $userId]);
            $this->audit->record('course.slot_booked', 'app.activities', $a->id, ['person_id' => $personId, 'date' => $date, 'start' => $start]);
        });
    }

    /** Toglie la prenotazione del turno di una lezione. */
    public function unbook(string $activityId, string $personId, string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new ActivityError('Scegli la lezione.');
        }
        if ($date < self::today()) {
            throw new ActivityError('La lezione è già passata.');
        }
        $n = CourseSlot::query()->where('activity_id', $activityId)->where('person_id', $personId)->where('lesson_date', $date)->whereNull('voided_at')
            ->update(['voided_at' => now()]);
        if ($n === 0) {
            throw new ActivityError('Per quella lezione non c\'è un turno prenotato.');
        }
        $this->audit->record('course.slot_unbooked', 'app.activities', $activityId, ['person_id' => $personId, 'date' => $date]);
    }

    /** Posti liberi di un turno in una lezione (turno da prenotare). */
    public function dayLeft(Activity $a, string $date, string $start): int
    {
        $held = [];
        foreach (CourseSlot::query()->where('activity_id', $a->id)->where('lesson_date', $date)->where('slot_start', $start)->whereNull('voided_at')->get() as $r) {
            $held[self::seats($a) === 1 ? self::holder($r) : 'p'.$r->person_id] = true;
        }

        return max(0, self::seats($a) - count($held));
    }

    /**
     * Le prossime lezioni (da oggi, al massimo $n nei prossimi 60 giorni) con i turni, i posti liberi e quello della persona.
     *
     * @return list<array{date: string, label: string, mine: string|null, slots: list<array{start: string, end: string, left: int}>}>
     */
    public function upcoming(Activity $a, ?string $personId, int $n = 6): array
    {
        $today = self::today();
        $out = [];
        if (! self::on($a) || self::mode($a) !== CourseSlots::WEEKLY) {
            return $out;
        }
        foreach ($this->lessonDates($a, $today, date('Y-m-d', (int) strtotime($today.' 12:00:00 UTC +60 days'))) as $d) {
            $slots = [];
            foreach ($this->daySlots($a, $d) as $t) {
                $slots[] = $t + ['left' => $this->dayLeft($a, $d, $t['start'])];
            }
            if ($slots === []) {
                continue;
            }
            $mine = $personId === null ? null : $this->bookedStart($a->id, $personId, $d);
            $out[] = ['date' => $d, 'label' => self::dayLabel($d), 'mine' => $mine, 'slots' => $slots];
            if (count($out) >= $n) {
                break;
            }
        }

        return $out;
    }

    /**
     * Le lezioni tra $from e $to in cui la persona ha un turno (fisso o prenotato), con l'orario del turno (PR 7, calendario).
     *
     * @return list<array{date: string, start: string, end: string}>
     */
    public function personLessons(Activity $a, string $personId, string $from, string $to): array
    {
        $out = [];
        if (! self::on($a)) {
            return $out;
        }
        foreach ($this->lessonDates($a, $from, $to) as $d) {
            $s = $this->personSlot($a, $personId, $d);
            if ($s !== null) {
                $out[] = ['date' => $d, 'start' => $s['start'], 'end' => $s['end']];
            }
        }

        return $out;
    }

    /**
     * Chi ha prenotato i turni delle lezioni indicate (per la scheda del corso), in ordine di turno e di nome.
     *
     * @param  list<string>  $dates
     * @return array<string, list<array{person_id: string, name: string, start: string}>>
     */
    public function bookings(string $activityId, array $dates): array
    {
        $out = [];
        if ($dates === []) {
            return $out;
        }
        $rows = CourseSlot::query()->where('activity_id', $activityId)->whereIn('lesson_date', $dates)->whereNull('voided_at')->get();
        $names = $this->names(array_values(array_unique(array_map(static fn (CourseSlot $r): string => $r->person_id, $rows->all()))));
        foreach ($rows as $r) {
            $d = $r->lesson_date?->format('Y-m-d');
            if ($d !== null) {
                $out[$d][] = ['person_id' => $r->person_id, 'name' => $names[$r->person_id] ?? '', 'start' => $r->slot_start];
            }
        }
        foreach ($out as $d => $list) {
            usort($list, static fn (array $x, array $y): int => [$x['start'], $x['name']] <=> [$y['start'], $y['name']]);
            $out[$d] = $list;
        }

        return $out;
    }

    /** Il corso ha turni fissi che valgono da oggi in poi (o prenotazioni di turni da oggi, PR 6). */
    public function inUse(string $activityId): bool
    {
        $today = self::today();

        return CourseSlot::query()->where('activity_id', $activityId)->whereNull('voided_at')
            ->whereRaw('((weekday > 0 AND (until_date IS NULL OR until_date >= ?)) OR lesson_date >= ?)', [$today, $today])
            ->exists();
    }

    /** A chi esce dal corso: i turni fissi finiscono il giorno prima di $from e le prenotazioni dei turni da $from si tolgono. */
    public function release(string $activityId, string $personId, string $from): void
    {
        $this->closeFixed($activityId, $personId, $from);
        CourseSlot::query()->where('activity_id', $activityId)->where('person_id', $personId)->whereNull('voided_at')->where('lesson_date', '>=', $from)
            ->update(['voided_at' => now()]);
    }

    /**
     * Chi resterebbe fuori se l'orario di un giorno della settimana cambiasse dal giorno $from: turni fissi che nel nuovo
     * orario non ci sono. Il cambio si blocca e si dice chi spostare.
     *
     * @return list<string> «giovedì 10:30–11:00: nomi»
     */
    public function outside(Activity $a, int $day, string $from, string $start, ?string $end): array
    {
        if (! self::on($a)) {
            return [];
        }
        $keep = array_column(CourseSlots::split($start, $end, $a->slot_minutes), 'start');
        $who = [];
        foreach ($this->fixedRows($a->id, $from) as $r) {
            if ($r->weekday === $day && ! in_array($r->slot_start, $keep, true) && self::coversDay($r, $day, $from)) {
                $who[CourseSlots::label($day, $r->slot_start, CourseSlots::addMinutes($r->slot_start, $a->slot_minutes))][] = $r->person_id;
            }
        }
        // Turno da prenotare (PR 6): le prenotazioni delle lezioni da $from di quel giorno della settimana fuori dal nuovo orario.
        foreach (CourseSlot::query()->where('activity_id', $a->id)->whereNull('voided_at')->where('lesson_date', '>=', $from)->orderBy('lesson_date')->orderBy('slot_start')->get() as $r) {
            $d = $r->lesson_date?->format('Y-m-d');
            if ($d !== null && (int) gmdate('N', (int) strtotime($d.' 12:00:00 UTC')) === $day && ! in_array($r->slot_start, $keep, true)) {
                $who[substr($d, 8, 2).'/'.substr($d, 5, 2).' '.$r->slot_start][] = $r->person_id;
            }
        }
        $names = $this->names(array_values(array_unique(array_merge([], ...array_values($who)))));
        $out = [];
        foreach ($who as $k => $ids) {
            $out[] = $k.': '.implode(', ', array_map(static fn (string $id): string => $names[$id] ?? '?', $ids));
        }

        return $out;
    }

    /** @return list<CourseSlot> i turni fissi che valgono dal giorno $from in poi (anche solo in parte) */
    private function fixedRows(string $activityId, string $from): array
    {
        return array_values(CourseSlot::query()->where('activity_id', $activityId)->where('weekday', '>', 0)->whereNull('voided_at')
            ->whereRaw('(until_date IS NULL OR until_date >= ?)', [$from])
            ->orderBy('from_date')->get()->all());
    }

    private function closeFixed(string $activityId, string $personId, string $from): void
    {
        $prev = date('Y-m-d', (int) strtotime($from.' 12:00:00 UTC -1 day'));
        foreach ($this->fixedRows($activityId, $from) as $r) {
            if ($r->person_id !== $personId) {
                continue;
            }
            if ($r->from_date !== null && $r->from_date->format('Y-m-d') >= $from) {
                $r->forceFill(['voided_at' => now()])->save();
            } else {
                $r->forceFill(['until_date' => $prev])->save();
            }
        }
    }

    /** Il turno vale almeno in un giorno di quella settimana dal giorno $from in poi. */
    private static function coversDay(CourseSlot $r, int $day, string $from): bool
    {
        $start = max($from, $r->from_date?->format('Y-m-d') ?? $from);
        $ts = (int) strtotime($start.' 12:00:00 UTC');
        $first = gmdate('Y-m-d', $ts + (($day - (int) gmdate('N', $ts) + 7) % 7) * 86400);

        return $r->until_date === null || $first <= $r->until_date->format('Y-m-d');
    }

    /** L'ora del turno prenotato dalla persona per quella lezione. */
    private function bookedStart(string $activityId, string $personId, string $date): ?string
    {
        $start = CourseSlot::query()->where('activity_id', $activityId)->where('person_id', $personId)->where('lesson_date', $date)->whereNull('voided_at')->value('slot_start');

        return is_string($start) ? $start : null;
    }

    /** @return list<string> le lezioni del corso tra $from e $to */
    private function lessonDates(Activity $a, string $from, string $to): array
    {
        $year = $this->activities->year($a);

        return LessonCalendar::dates($a, $a->starts_on?->format('Y-m-d') ?? $year['start'], $a->ends_on?->format('Y-m-d') ?? $year['end'], $from, $to);
    }

    /** «lunedì 23/03» */
    private static function dayLabel(string $date): string
    {
        $days = [1 => 'lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'];

        return $days[(int) gmdate('N', (int) strtotime($date.' 12:00:00 UTC'))].' '.substr($date, 8, 2).'/'.substr($date, 5, 2);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }

    private static function holder(CourseSlot $r): string
    {
        return $r->group_key !== null ? 'g'.$r->group_key : 'p'.$r->person_id;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach ($this->connection()->table('app.people')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name']) as $p) {
            if (is_string($p->id ?? null)) {
                $out[$p->id] = trim((is_string($p->last_name ?? null) ? $p->last_name : '').' '.(is_string($p->first_name ?? null) ? $p->first_name : ''));
            }
        }

        return $out;
    }

    private static function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }
}
