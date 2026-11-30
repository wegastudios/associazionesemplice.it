<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

/**
 * Il calendario delle lezioni di un corso, in un posto solo (passo C1): i giorni della settimana del corso dentro il periodo
 * del corso e quello chiesto. Prima stava in quattro copie (prova gratuita, presenze, prenotazioni, dati della scheda).
 * Le eccezioni (lezioni annullate o spostate) e i giorni rossi si aggiungono qui nei passi C2 e C3.
 */
final class CourseCalendar
{
    /**
     * Le lezioni tra $from e $to (compresi), in ordine. Inizio o fine del corso a null = senza limite da quella parte.
     *
     * @param  list<int>  $weekdays  1 = lunedì … 7 = domenica
     * @return list<string> Y-m-d
     */
    public static function dates(array $weekdays, ?string $courseFrom, ?string $courseTo, string $from, string $to): array
    {
        $lo = $courseFrom !== null && $courseFrom > $from ? $courseFrom : $from;
        $hi = $courseTo !== null && $courseTo < $to ? $courseTo : $to;
        $out = [];
        foreach (array_unique($weekdays) as $w) {
            array_push($out, ...SessionRules::weeklyDates($lo, $hi, $w));
        }
        sort($out);

        return $out;
    }
}
