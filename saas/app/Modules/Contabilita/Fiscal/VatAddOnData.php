<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;

/** Liquidazioni IVA chiuse e impostazioni degli anni, per il ritiro del Fiscale (saas/docs/ADDON.md). La prima nota resta. */
final readonly class VatAddOnData implements AddOnData
{
    public function __construct(private VatRegisters $vat) {}

    public function feature(): Feature
    {
        return Feature::VatRegisters;
    }

    public function count(): int
    {
        return $this->vat->count();
    }

    public function purge(): int
    {
        return $this->vat->purge();
    }
}
