<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Data;

use App\Modules\Fatturazione\Rules\Amounts;

/**
 * Riga di fattura. Importi in centesimi, quantità in millesimi (1000 = 1). `vatRate` è la percentuale intera (22, 10,
 * 5, 4, 0); con aliquota 0 serve la `nature` (N1, N2.1, N2.2, N3.x, N4…) e conviene il riferimento normativo.
 */
final readonly class InvoiceLine
{
    public function __construct(
        public string $description,
        public int $quantityMilli,
        public int $unitPriceCents,
        public int $vatRate,
        public ?string $nature = null,
        public ?string $legalReference = null,
        public ?string $unit = null,
    ) {}

    /** Prezzo totale della riga in centesimi (quantità × prezzo, arrotondato al centesimo). */
    public function totalCents(): int
    {
        return Amounts::roundDiv($this->quantityMilli * $this->unitPriceCents, 1000);
    }
}
