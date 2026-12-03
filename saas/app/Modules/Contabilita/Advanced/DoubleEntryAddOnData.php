<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;

/** Sottoconti e conti delle categorie della partita doppia, per il ritiro della Contabilità avanzata (saas/docs/ADDON.md). La prima nota resta. */
final readonly class DoubleEntryAddOnData implements AddOnData
{
    public function __construct(private DoubleEntry $ledger) {}

    public function feature(): Feature
    {
        return Feature::DoubleEntry;
    }

    public function count(): int
    {
        return $this->ledger->count();
    }

    public function purge(): int
    {
        return $this->ledger->purge();
    }
}
