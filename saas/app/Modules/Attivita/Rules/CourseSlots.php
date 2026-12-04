<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

use App\Modules\Attivita\Contracts\ActivityError;

/**
 * Regole dei corsi a turni senza database (piano turni del 4/12/2026, PR 5; come CourseSlots del plugin 1.4.0): ogni
 * fascia dell'orario settimanale si divide in turni di N minuti; un turno fisso è un giorno della settimana e un'ora di inizio.
 */
final class CourseSlots
{
    public const FIXED = 'fixed';

    public const WEEKLY = 'weekly';

    private const DAYS = [1 => 'lunedì', 2 => 'martedì', 3 => 'mercoledì', 4 => 'giovedì', 5 => 'venerdì', 6 => 'sabato', 7 => 'domenica'];

    /**
     * I turni di un orario; nessuno se l'orario manca o è più corto di un turno.
     *
     * @return list<array{start: string, end: string}>
     */
    public static function split(?string $start, ?string $end, int $minutes): array
    {
        if ($start === null || $end === null || $minutes < 5) {
            return [];
        }
        $out = [];
        for ($t = self::minutes($start); $t + $minutes <= self::minutes($end); $t += $minutes) {
            $out[] = ['start' => self::hm($t), 'end' => self::hm($t + $minutes)];
        }

        return $out;
    }

    /**
     * Ogni fascia di un corso a turni dura almeno un turno.
     *
     * @param  array<int|string, mixed>  $schedule
     *
     * @throws ActivityError
     */
    public static function validate(array $schedule, int $minutes): void
    {
        if ($schedule === []) {
            throw new ActivityError('Un corso a turni ha bisogno dell\'orario settimanale: scrivi inizio e fine di ogni lezione.');
        }
        foreach ($schedule as $s) {
            $start = is_array($s) && is_string($s['start'] ?? null) ? $s['start'] : null;
            $end = is_array($s) && is_string($s['end'] ?? null) ? $s['end'] : null;
            if (self::split($start, $end, $minutes) === []) {
                throw new ActivityError('In un corso a turni ogni lezione dura almeno un turno ('.$minutes.' minuti).');
            }
        }
    }

    /**
     * I turni fissi che si possono scegliere dal giorno $from: per ogni giorno della settimana le fasce che valgono quel
     * giorno o, se nessuna, la prima che inizia dopo.
     *
     * @param  array<int|string, mixed>  $schedule
     * @return list<array{day: int, start: string, end: string}> in ordine di giorno e ora
     */
    public static function choices(array $schedule, string $from, int $minutes): array
    {
        $byDay = [];
        foreach ($schedule as $s) {
            if (! is_array($s) || ! is_numeric($s['day'] ?? null) || ! is_string($s['start'] ?? null) || ! is_string($s['end'] ?? null)) {
                continue;
            }
            $until = is_string($s['until'] ?? null) ? $s['until'] : null;
            if ($until !== null && $until < $from) {
                continue;
            }
            $f = is_string($s['from'] ?? null) ? $s['from'] : null;
            $byDay[(int) $s['day']][] = ['start' => $s['start'], 'end' => $s['end'], 'now' => $f === null || $f <= $from, 'from' => $f ?? ''];
        }
        $out = [];
        foreach ($byDay as $day => $rows) {
            $now = array_values(array_filter($rows, static fn (array $r): bool => $r['now']));
            if ($now === []) {
                usort($rows, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
                $now = array_values(array_filter($rows, static fn (array $r): bool => $r['from'] === $rows[0]['from']));
            }
            foreach ($now as $r) {
                foreach (self::split($r['start'], $r['end'], $minutes) as $t) {
                    $out[] = ['day' => $day, 'start' => $t['start'], 'end' => $t['end']];
                }
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['day'], $a['start']] <=> [$b['day'], $b['start']]);

        return $out;
    }

    /** @return array{0: int, 1: string}|null il turno scelto in un modulo («4|10:30») */
    public static function parse(?string $key): ?array
    {
        return is_string($key) && preg_match('/^([1-7])\|(([01]\d|2[0-3]):[0-5]\d)$/', $key, $m) === 1 ? [(int) $m[1], $m[2]] : null;
    }

    /** Da che giorno vale il turno fisso scelto all'iscrizione: oggi, o il primo giorno del primo mese dovuto se è più avanti. */
    public static function enrollFrom(string $startMonth, string $today): string
    {
        return max($today, $startMonth.'-01');
    }

    /** «giovedì 10:30–11:00» */
    public static function label(int $day, string $start, string $end): string
    {
        return (self::DAYS[$day] ?? '').' '.$start.'–'.$end;
    }

    public static function addMinutes(string $hm, int $minutes): string
    {
        return self::hm(self::minutes($hm) + $minutes);
    }

    public static function minutes(string $hm): int
    {
        return (int) substr($hm, 0, 2) * 60 + (int) substr($hm, 3, 2);
    }

    private static function hm(int $t): string
    {
        return sprintf('%02d:%02d', intdiv($t, 60) % 24, $t % 60);
    }
}
