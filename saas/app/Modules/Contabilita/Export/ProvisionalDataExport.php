<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Export;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\ProvisionalStatement;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;

/** Le situazioni di fine mese nell'esportazione completa, solo con l'add-on attivo (un add-on tolto non si esporta). */
final readonly class ProvisionalDataExport implements DataExport
{
    public function __construct(private ProvisionalStatement $statement) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting) || ! $this->statement->enabled()) {
            return [];
        }
        $rows = [];
        foreach (array_reverse($this->statement->snapshots()) as $x) {
            $rows[] = [(string) $x['fiscal_year'], $x['month'], Money::plain($x['month_income']), Money::plain($x['month_expense']),
                Money::plain($x['ytd_income']), Money::plain($x['ytd_expense']), $x['source'] === 'monthly' ? 'fine mese' : 'ricostruita', $x['created_at']];
        }
        if ($rows === []) {
            return [];
        }

        return ['fiscale/situazione-mensile.csv' => Csv::build(['Anno fiscale', 'Mese', 'Entrate del mese', 'Uscite del mese', 'Entrate dall\'inizio dell\'anno', 'Uscite dall\'inizio dell\'anno', 'Origine', 'Salvata il'], $rows)];
    }
}
