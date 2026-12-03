<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Bacheca: limite dei 400.000 € della L. 398 vicino o superato, versamenti trimestrali scaduti o vicini. */
final readonly class L398Home implements HomeWidget
{
    public function __construct(private L398Service $l398) {}

    public function items(Operator $operator): array
    {
        if (! $this->l398->enabled() || ! $operator->can(Ability::ViewAccounting)) {
            return [];
        }

        return array_map(static fn (array $a): HomeItem => HomeItem::todo($a['text'], '/gestionale/legge-398', $a['danger'] ? 'danger' : 'warn', 'Apri il regime L.398', 35), $this->l398->alerts());
    }
}
