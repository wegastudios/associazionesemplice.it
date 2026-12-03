<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Bacheca: liquidazioni IVA da chiudere o da versare, scadute o in scadenza nei prossimi giorni. */
final readonly class VatHome implements HomeWidget
{
    public function __construct(private VatRegisters $vat) {}

    public function items(Operator $operator): array
    {
        if (! $this->vat->enabled() || ! $operator->can(Ability::ViewAccounting)) {
            return [];
        }
        $out = [];
        foreach ($this->vat->alerts() as $a) {
            $due = date('d/m/Y', (int) strtotime($a['due']));
            $what = $a['closed'] ? 'saldo a debito '.Money::format($a['payable'] ?? 0).' da versare' : 'chiudi il periodo e passa i registri al commercialista';
            $out[] = HomeItem::todo('IVA di '.mb_strtolower($a['label']).': '.$what.($a['overdue'] ? ' (scaduta il ' : ' entro il ').$due.($a['overdue'] ? ')' : '').'.',
                '/gestionale/registri-iva', $a['overdue'] ? 'danger' : 'warn', 'Apri i registri IVA', 35);
        }

        return $out;
    }
}
