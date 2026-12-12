<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;

/** Voci dei contributi pubblici e pubblicazioni segnate, per il ritiro del Fiscale (saas/docs/ADDON.md). La prima nota resta. */
final readonly class TransparencyAddOnData implements AddOnData
{
    public function __construct(private TransparencyService $transparency) {}

    public function feature(): Feature
    {
        return Feature::Transparency;
    }

    public function count(): int
    {
        return $this->transparency->count();
    }

    public function purge(): int
    {
        return $this->transparency->purge();
    }
}
