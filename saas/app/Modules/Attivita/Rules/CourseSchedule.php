<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

use App\Modules\Attivita\Contracts\ActivityError;

/**
 * Orario settimanale di un corso (piano turni del 4/12/2026, PR 1; stesso formato delle lezioni settimanali del plugin):
 * per ogni giorno della settimana una o più fasce con inizio e fine, valide da una data e fino a una data (vuote = per
 * tutto il corso). Il cambio d'orario da una data (PR 3) chiude una fascia e ne apre un'altra.
 *
 * Una fascia: ['day' => 1..7, 'start' => 'HH:MM', 'end' => 'HH:MM', 'from' => 'AAAA-MM-GG'|null, 'until' => 'AAAA-MM-GG'|null].
 */
final class CourseSchedule
{
    private const DAYS = [1 => 'lunedì', 2 => 'martedì', 3 => 'mercoledì', 4 => 'giovedì', 5 => 'venerdì', 6 => 'sabato', 7 => 'domenica'];

    /** Massimo di fasce per corso. */
    private const MAX = 28;

    /**
     * Controlla e mette in ordine le fasce inviate. I giorni devono essere tra quelli delle lezioni; due fasce dello
     * stesso giorno e dello stesso periodo non si sovrappongono.
     *
     * @param  array<int|string, mixed>  $rows
     * @param  list<int>  $weekdays
     * @return list<array{day: int, start: string, end: string, from: string|null, until: string|null}>
     *
     * @throws ActivityError
     */
    public static function normalize(array $rows, array $weekdays): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $start = self::time($row['start'] ?? null);
            $end = self::time($row['end'] ?? null);
            if ($start === null && $end === null) {
                continue; // riga lasciata vuota
            }
            $day = is_numeric($row['day'] ?? null) ? (int) $row['day'] : 0;
            if (! isset(self::DAYS[$day])) {
                throw new ActivityError('Orario: giorno della settimana non valido.');
            }
            if (! in_array($day, $weekdays, true)) {
                throw new ActivityError('Orario: il '.self::DAYS[$day].' non è tra i giorni delle lezioni.');
            }
            if ($start === null || $end === null || $end <= $start) {
                throw new ActivityError('Orario del '.self::DAYS[$day].': scrivi l\'ora di inizio e quella di fine, dopo l\'inizio.');
            }
            $from = self::date($row['from'] ?? null);
            $until = self::date($row['until'] ?? null);
            if ($from !== null && $until !== null && $until < $from) {
                throw new ActivityError('Orario del '.self::DAYS[$day].': la data di fine è prima di quella di inizio.');
            }
            $out[] = ['day' => $day, 'start' => $start, 'end' => $end, 'from' => $from, 'until' => $until];
        }
        if (count($out) > self::MAX) {
            throw new ActivityError('Orario: al massimo '.self::MAX.' fasce.');
        }
        usort($out, static fn (array $a, array $b): int => [$a['day'], $a['from'] ?? '', $a['start']] <=> [$b['day'], $b['from'] ?? '', $b['start']]);

        foreach ($out as $i => $a) {
            foreach (array_slice($out, $i + 1) as $b) {
                if ($a['day'] === $b['day'] && self::periodsOverlap($a, $b) && $a['start'] < $b['end'] && $b['start'] < $a['end']) {
                    throw new ActivityError('Orario del '.self::DAYS[$a['day']].': due fasce si sovrappongono.');
                }
            }
        }

        return $out;
    }

    /**
     * Le fasce di quella data (prima delle lezioni spostate), in ordine di inizio.
     *
     * @param  array<int|string, mixed>  $schedule
     * @return list<array{start: string, end: string}>
     */
    public static function forDate(array $schedule, string $date): array
    {
        $ts = strtotime($date.' 12:00:00 UTC');
        if ($ts === false) {
            return [];
        }
        $dow = (int) gmdate('N', $ts);
        $out = [];
        foreach ($schedule as $s) {
            if (! is_array($s) || (is_numeric($s['day'] ?? null) ? (int) $s['day'] : 0) !== $dow) {
                continue;
            }
            $from = self::date($s['from'] ?? null);
            $until = self::date($s['until'] ?? null);
            $start = self::time($s['start'] ?? null);
            $end = self::time($s['end'] ?? null);
            if ($start === null || $end === null || ($from !== null && $date < $from) || ($until !== null && $date > $until)) {
                continue;
            }
            $out[] = ['start' => $start, 'end' => $end];
        }
        usort($out, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $out;
    }

    /**
     * In breve per elenchi e area soci: «lunedì 18:00–19:00, giovedì 18:00–19:00» (le fasce valide in quella data, di
     * partenza oggi). Vuoto se l'orario non c'è.
     *
     * @param  array<int|string, mixed>  $schedule
     */
    public static function label(array $schedule, ?string $date = null): string
    {
        $date ??= now('Europe/Rome')->toDateString();
        $parts = [];
        foreach ($schedule as $s) {
            if (! is_array($s)) {
                continue;
            }
            $day = is_numeric($s['day'] ?? null) ? (int) $s['day'] : 0;
            $until = self::date($s['until'] ?? null);
            $start = self::time($s['start'] ?? null);
            $end = self::time($s['end'] ?? null);
            if (! isset(self::DAYS[$day]) || $start === null || $end === null || ($until !== null && $until < $date)) {
                continue;
            }
            $from = self::date($s['from'] ?? null);
            $parts[] = self::DAYS[$day].' '.$start.'–'.$end.($from !== null && $from > $date ? ' (dal '.self::italian($from).')' : '');
        }

        return implode(', ', $parts);
    }

    /**
     * @param  array{from: string|null, until: string|null}  $a
     * @param  array{from: string|null, until: string|null}  $b
     */
    private static function periodsOverlap(array $a, array $b): bool
    {
        return ($a['until'] === null || $b['from'] === null || $b['from'] <= $a['until'])
            && ($b['until'] === null || $a['from'] === null || $a['from'] <= $b['until']);
    }

    private static function time(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1 ? $v : null;
    }

    private static function date(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
    }

    private static function italian(string $date): string
    {
        return substr($date, 8, 2).'/'.substr($date, 5, 2).'/'.substr($date, 0, 4);
    }
}
