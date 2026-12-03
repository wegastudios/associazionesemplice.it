<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;

/** Tipi di provento, plusvalenze, versamenti e opzione della L. 398, per il ritiro del Fiscale (saas/docs/ADDON.md). La prima nota resta. */
final readonly class L398AddOnData implements AddOnData
{
    public function __construct(private L398Service $l398) {}

    public function feature(): Feature
    {
        return Feature::L398;
    }

    public function count(): int
    {
        return $this->l398->count();
    }

    public function purge(): int
    {
        return $this->l398->purge();
    }
}
