<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;

/** I contributi pubblici dell'anno prima e di quello in corso nell'esportazione completa, solo con la funzione accesa. */
final readonly class TransparencyDataExport implements DataExport
{
    public function __construct(private TransparencyService $transparency) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting) || ! $this->transparency->enabled()) {
            return [];
        }
        $year = (int) now('Europe/Rome')->format('Y');
        $rows = [];
        foreach ([$year - 1, $year] as $y) {
            $data = $this->transparency->year($y);
            foreach ($data['rows'] as $r) {
                $rows[] = [(string) $y, $r['date'], $r['description'], Money::plain($r['amount']), $data['published_on'] ?? ''];
            }
        }

        return $rows === [] ? [] : ['fiscale/contributi-pubblici.csv' => Csv::build(['Anno', 'Data dell\'incasso', 'Descrizione', 'Importo', 'Pubblicati il'], $rows)];
    }
}
