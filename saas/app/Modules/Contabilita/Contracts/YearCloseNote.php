<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * Avvisi informativi accanto a «Emetti il rendiconto definitivo»: un modulo segnala cosa resta aperto, senza bloccare la
 * chiusura (per i blocchi c'è l'evento FiscalYearClosed).
 */
interface YearCloseNote
{
    public const TAG = 'contabilita.year_close_notes';

    /** @return list<string> avvisi informativi (in giallo) */
    public function notes(int $year, string $startsOn, string $endsOn): array;

    /** @return list<string> i motivi per cui l'anno non si chiude (in rosso; il blocco vero resta il listener di FiscalYearClosed) */
    public function blockers(int $year): array;
}
