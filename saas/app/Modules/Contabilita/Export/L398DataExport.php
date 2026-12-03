<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\L398Service;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;

/** Il prospetto L. 398 dell'anno in corso e di quello prima nell'esportazione completa, solo con l'add-on attivo. */
final readonly class L398DataExport implements DataExport
{
    public function __construct(private L398Service $l398) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting) || ! $this->l398->enabled() || $this->l398->since() === null) {
            return [];
        }
        $year = (int) now('Europe/Rome')->format('Y');
        $rows = [];
        foreach ([$year - 1, $year] as $y) {
            foreach ($this->l398->year($y)['months'] as $m) {
                $rows[] = [$m['month'], $m['in_regime'] ? 'sì' : 'no', Money::plain($m['taxable']), Money::plain($m['vat']), Money::plain($m['deduction']), Money::plain($m['due']), Money::plain($m['cumulative'])];
            }
        }

        return ['fiscale/prospetto-legge-398.csv' => Csv::build(['Mese', 'In regime', 'Proventi commerciali', 'IVA', 'Detrazione forfettaria', 'IVA dovuta', 'Proventi dall\'inizio dell\'anno'], $rows)];
    }
}
