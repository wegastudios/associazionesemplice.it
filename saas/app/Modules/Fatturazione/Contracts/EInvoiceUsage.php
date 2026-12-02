<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Contracts;

/** Consumo di fatture elettroniche per il resoconto al portale. */
interface EInvoiceUsage
{
    /** Fatture inviate dall'associazione nell'anno solare in corso (le scartate non contano). */
    public function sentThisYear(string $orgId): int;
}
