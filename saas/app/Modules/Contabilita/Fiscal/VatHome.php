<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/** Bacheca: periodi IVA da chiudere e passare al commercialista, come promemoria (si spengono dalle regole fiscali). */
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
            // Promemoria, mai in rosso (titolare 9/12/2026): la liquidazione e il versamento li segue il commercialista.
            $out[] = HomeItem::todo('IVA di '.mb_strtolower($a['label']).': chiudi il periodo e passa i registri al commercialista (scadenza '.$due.').',
                '/gestionale/registri-iva', 'warn', 'Apri i registri IVA', 35);
        }

        return $out;
    }
}
