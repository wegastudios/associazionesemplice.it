<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

/**
 * Il calendario delle lezioni di un corso, in un posto solo (passo C1): i giorni della settimana del corso dentro il periodo
 * del corso e quello chiesto, con le eccezioni (passo C2): una lezione annullata non c'è, una spostata c'è alla nuova data.
 * Con i giorni rossi (passo C3) una lezione settimanale in un giorno festivo o di chiusura salta, salvo «Tieni la lezione»
 * (eccezione keep) o le presenze già segnate; le lezioni spostate non saltano (la data l'ha scelta la segreteria).
 */
final class CourseCalendar
{
    /**
     * Le lezioni tra $from e $to (compresi), in ordine. Inizio o fine del corso a null = senza limite da quella parte.
     *
     * @param  list<int>  $weekdays  1 = lunedì … 7 = domenica
     * @param  list<array{date: string, action: string, new_date: string|null}>  $exceptions  le eccezioni del corso (tutte)
     * @param  array<string, string>  $red  i giorni rossi che valgono per il corso, data => motivo
     * @param  list<string>  $attended  le date con le presenze segnate (restano anche se rosse)
     * @return list<string> Y-m-d
     */
    public static function dates(array $weekdays, ?string $courseFrom, ?string $courseTo, string $from, string $to, array $exceptions = [], array $red = [], array $attended = []): array
    {
        $lo = $courseFrom !== null && $courseFrom > $from ? $courseFrom : $from;
        $hi = $courseTo !== null && $courseTo < $to ? $courseTo : $to;
        $out = [];
        foreach (array_unique($weekdays) as $w) {
            array_push($out, ...SessionRules::weeklyDates($lo, $hi, $w));
        }
        if ($red !== []) {
            $out = array_values(array_filter($out, static fn (string $d): bool => ! isset($red[$d]) || self::kept($d, $exceptions) || in_array($d, $attended, true)));
        }
        if ($exceptions !== []) {
            $out = self::apply($out, $weekdays, $courseFrom, $courseTo, $from, $to, $exceptions);
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /**
     * Le lezioni settimanali saltate per un giorno rosso (per la scheda del corso, con «Tieni la lezione»).
     *
     * @param  list<int>  $weekdays
     * @param  list<array{date: string, action: string, new_date: string|null}>  $exceptions
     * @param  array<string, string>  $red
     * @param  list<string>  $attended
     * @return list<array{date: string, reason: string}>
     */
    public static function skipped(array $weekdays, ?string $courseFrom, ?string $courseTo, string $from, string $to, array $exceptions, array $red, array $attended = []): array
    {
        $out = [];
        foreach (self::dates($weekdays, $courseFrom, $courseTo, $from, $to) as $d) {
            if (isset($red[$d]) && ! self::kept($d, $exceptions) && ! in_array($d, $attended, true) && ! self::changed($d, $exceptions)) {
                $out[] = ['date' => $d, 'reason' => $red[$d]];
            }
        }

        return $out;
    }

    /** @param  list<array{date: string, action: string, new_date: string|null}>  $exceptions */
    private static function kept(string $date, array $exceptions): bool
    {
        foreach ($exceptions as $e) {
            if ($e['date'] === $date && $e['action'] === 'keep') {
                return true;
            }
        }

        return false;
    }

    /** @param  list<array{date: string, action: string, new_date: string|null}>  $exceptions */
    private static function changed(string $date, array $exceptions): bool
    {
        foreach ($exceptions as $e) {
            if ($e['date'] === $date && $e['action'] !== 'keep') {
                return true;
            }
        }

        return false;
    }

    /**
     * Le lezioni annullate o spostate escono dal giorno di origine; quelle spostate entrano alla nuova data se cade nel periodo
     * chiesto (anche quando il giorno di origine è fuori).
     *
     * @param  list<string>  $dates
     * @param  list<int>  $weekdays
     * @param  list<array{date: string, action: string, new_date: string|null}>  $exceptions
     * @return list<string>
     */
    private static function apply(array $dates, array $weekdays, ?string $courseFrom, ?string $courseTo, string $from, string $to, array $exceptions): array
    {
        $gone = [];
        foreach ($exceptions as $e) {
            if ($e['action'] === 'cancel' || $e['action'] === 'move') {
                $gone[$e['date']] = true;
            }
        }
        $out = array_values(array_filter($dates, static fn (string $d): bool => ! isset($gone[$d])));
        foreach ($exceptions as $e) {
            // Solo lezioni vere: il giorno di origine è un giorno del corso, dentro il periodo del corso.
            $real = in_array((int) date('N', (int) strtotime($e['date'])), $weekdays, true)
                && ($courseFrom === null || $e['date'] >= $courseFrom) && ($courseTo === null || $e['date'] <= $courseTo);
            if ($e['action'] === 'move' && $real && $e['new_date'] !== null && $e['new_date'] >= $from && $e['new_date'] <= $to) {
                $out[] = $e['new_date'];
            }
        }

        return $out;
    }
}
