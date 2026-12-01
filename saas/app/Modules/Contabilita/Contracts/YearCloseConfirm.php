<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * Cose da confermare per chiudere l'anno fiscale (nel plugin il filtro `asem_year_close_confirm`): la chiusura riparte
 * solo con la spunta «chiudo anche se…». Il controllo vero resta nel listener di FiscalYearClosed, che legge
 * FiscalYearClosed::$confirmed.
 */
interface YearCloseConfirm
{
    public const CONFIRM_TAG = 'contabilita.year_close_confirms';

    /** @return list<string> le frasi da confermare (vuoto: nulla da confermare) */
    public function confirmations(int $year): array;

    /** Il testo della spunta di conferma accanto a «Emetti il rendiconto definitivo». */
    public function confirmLabel(): string;
}
