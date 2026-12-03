<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;

/**
 * Nell'esportazione completa, solo con l'add-on attivo: il piano dei conti con i sottoconti, il conto di ogni
 * categoria e il libro giornale dell'anno in corso e di quello prima.
 */
final readonly class DoubleEntryDataExport implements DataExport
{
    public function __construct(private DoubleEntry $ledger, private AssetRegister $assets, private FinancialStatements $statements) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting) || ! $this->ledger->enabled()) {
            return [];
        }
        $names = $this->ledger->names();
        $chart = [];
        foreach ($this->ledger->chart() as $a) {
            $chart[] = [$a['code'], $a['name'], $a['nature'], $a['section']];
        }
        $cats = [];
        foreach ($this->ledger->categories() as $c) {
            $cats[] = [$c['name'], $c['code'], $names[$c['code']] ?? '', $c['chosen'] ? 'scelto' : 'di partenza'];
        }
        $files = [
            'contabilita-avanzata/piano-dei-conti.csv' => Csv::build(['Codice', 'Conto', 'Natura', 'Sezione'], $chart),
            'contabilita-avanzata/conti-delle-categorie.csv' => Csv::build(['Categoria', 'Codice', 'Conto', 'Scelta'], $cats),
        ];
        $known = array_column($this->ledger->bookYears(), 'year');
        $year = (int) now('Europe/Rome')->format('Y');
        foreach ([$year - 1, $year] as $y) {
            if (in_array($y, $known, true)) {
                $files['contabilita-avanzata/libro-giornale-'.$y.'.csv'] = DoubleEntryCsv::journal($this->ledger->journal($y), $names);
                $files['contabilita-avanzata/stato-patrimoniale-'.$y.'.csv'] = DoubleEntryCsv::balanceSheet($this->statements->balanceSheet($y), $y);
                $files['contabilita-avanzata/rendiconto-gestionale-'.$y.'.csv'] = DoubleEntryCsv::operatingStatement($this->statements->operatingStatement($y), $y);
            }
        }
        if (in_array($year, $known, true)) {
            $rows = [];
            foreach ($this->assets->register($year) as $a) {
                $rows[] = [$a['name'], $a['kind'], $a['acquired_on'], $a['disposed_on'] ?? '', Money::plain($a['cost']), Money::plain($a['rate_bp']), $a['half_first'] ? 'sì' : 'no',
                    Money::plain($a['quota']), Money::plain($a['fund']), Money::plain($a['residual'])];
            }
            $files['contabilita-avanzata/registro-cespiti-'.$year.'.csv'] = Csv::build(['Bene', 'Tipo', 'Acquisto', 'Dismissione', 'Costo', 'Aliquota %', 'Metà il primo anno',
                'Quota dell\'anno', 'Fondo a fine anno', 'Residuo'], $rows);
        }

        return $files;
    }
}
