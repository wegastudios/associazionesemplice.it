<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Bacheca: i contributi pubblici dell'anno prima da pubblicare entro la scadenza (L. 124/2017). */
final readonly class TransparencyHome implements HomeWidget
{
    public function __construct(private TransparencyService $transparency) {}

    public function items(Operator $operator): array
    {
        if (! $this->transparency->enabled() || ! $operator->can(Ability::ViewAccounting)) {
            return [];
        }

        return array_map(static fn (array $a): HomeItem => HomeItem::todo($a['text'], '/gestionale/trasparenza', $a['danger'] ? 'danger' : 'warn', 'Apri la trasparenza', 35), $this->transparency->alerts());
    }
}
