<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Contabilita\Rules\ProvisionalRules;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Bacheca: gli avvisi sulla tendenza di fine anno del rendiconto provvisorio (dal plugin, BalanceWatch::alerts_for). */
final readonly class ProvisionalHome implements HomeWidget
{
    public function __construct(private ProvisionalStatement $statement) {}

    public function items(Operator $operator): array
    {
        if (! $this->statement->enabled() || ! $operator->can(Ability::ViewAccounting)) {
            return [];
        }

        return array_map(static fn (array $a): HomeItem => HomeItem::todo('Rendiconto provvisorio: '.mb_strtolower(ProvisionalRules::title($a['kind'])),
            '/gestionale/rendiconto-provvisorio', 'warn', ProvisionalRules::message($a), 40), $this->statement->alerts());
    }
}
