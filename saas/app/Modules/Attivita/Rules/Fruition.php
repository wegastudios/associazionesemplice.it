<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Rules;

/**
 * Cosa di un incasso è già «fruito» (dal plugin, ActivityReset, passo R1 di «cancellazioni e rimborsi»). Lo stesso criterio
 * vale per restituire e per annullare: il già fruito resta in prima nota così com'è.
 *
 * - un incasso di una data è fruito se la data è già svolta (oggi solo dopo l'orario di inizio);
 * - un incasso di un mese è fruito se nel mese c'è almeno una lezione già svolta;
 * - senza data né mese, se l'attività è già cominciata.
 *
 * Con la restituzione, di un mese di corso in parte svolto si rende la quota delle lezioni non tenute.
 *
 * @phpstan-type Context array{today: string, now: string, sessions: array<string, array{date: string, start: string}>, held: list<string>}
 */
final class Fruition
{
    /** Una data è svolta: prima di oggi, oppure oggi con l'orario di inizio già passato. */
    public static function occurred(string $date, string $start, string $today, string $now): bool
    {
        return $date < $today || ($date === $today && $start !== '' && substr($start, 0, 5) <= $now);
    }

    /**
     * @param  Context  $ctx
     */
    public static function fruited(?string $sessionId, ?string $month, array $ctx): bool
    {
        if ($sessionId !== null && $sessionId !== '') {
            $s = $ctx['sessions'][$sessionId] ?? null;

            return $s !== null && self::occurred($s['date'], $s['start'], $ctx['today'], $ctx['now']); // data annullata o sparita: non fruita
        }
        $month = self::month($month);
        foreach ($ctx['held'] as $d) {
            if (($month === null || str_starts_with($d, $month)) && self::occurred($d, '', $ctx['today'], $ctx['now'])) {
                return true;
            }
        }
        if ($month === null) {
            foreach ($ctx['sessions'] as $s) {
                if (self::occurred($s['date'], $s['start'], $ctx['today'], $ctx['now'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Quanto di un incasso si restituisce: tutto se non è fruito; di un mese di corso in parte svolto la quota delle lezioni
     * non ancora tenute (importo × lezioni rimaste / lezioni del mese da $since); altrimenti niente.
     *
     * @param  Context  $ctx
     * @param  list<string>  $monthDates  le lezioni del mese (per i corsi a lezioni quelle fissate); vuoto per gli eventi
     * @param  string|null  $since  primo giorno pagato nel mese (prova a metà mese), null = tutto il mese
     */
    public static function refundCents(int $amount, ?string $sessionId, ?string $month, array $ctx, array $monthDates, ?string $since = null): int
    {
        if (! self::fruited($sessionId, $month, $ctx)) {
            return $amount;
        }
        $month = self::month($month);
        if (($sessionId !== null && $sessionId !== '') || $month === null || $monthDates === []) {
            return 0;
        }
        $since = $since !== null && str_starts_with($since, $month) ? $since : $month.'-01';
        $total = count(array_filter($monthDates, static fn (string $d): bool => $d >= $since));
        $held = count(array_filter($ctx['held'], static fn (string $d): bool => str_starts_with($d, $month) && $d >= $since && self::occurred($d, '', $ctx['today'], $ctx['now'])));

        return $total > $held ? (int) round($amount * ($total - $held) / $total) : 0;
    }

    private static function month(?string $month): ?string
    {
        return $month !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? $month : null;
    }
}
