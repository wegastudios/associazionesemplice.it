<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Home;

use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Home: i saldi dei conti aperti e, finché c'è, l'avviso di un conto sotto zero (solo avviso, titolare 1/12/2026). */
final readonly class AccountingHome implements HomeWidget
{
    public function __construct(private Ledger $ledger) {}

    public function items(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting)) {
            return [];
        }
        $balances = $this->ledger->balances();
        $accounts = $this->ledger->openAccounts();
        $items = [];
        foreach ($accounts as $a) {
            if (($balances[$a['id']] ?? 0) < 0) {
                $items[] = HomeItem::todo('Il conto «'.$a['name'].'» è sotto zero', '/gestionale/prima-nota', 'warn', 'Controlla se manca un incasso', 20);
            }
        }
        if (! $operator->can(Ability::ViewFunds)) {
            return $items;
        }

        return [...$items, ...array_map(static fn (array $a): HomeItem => HomeItem::stat($a['name'], Money::format($balances[$a['id']] ?? 0), '/gestionale/conti'), $accounts)];
    }
}
