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

    /** @return list<string> */
    public function notes(int $year, string $startsOn, string $endsOn): array;
}
