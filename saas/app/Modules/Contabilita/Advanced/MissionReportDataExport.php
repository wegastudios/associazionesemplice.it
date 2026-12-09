<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;

/** Nell'esportazione completa: la relazione di missione di ogni anno che ne ha una, un file per anno. */
final readonly class MissionReportDataExport implements DataExport
{
    public function __construct(private MissionReport $report) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewAccounting) || ! $this->report->enabled()) {
            return [];
        }
        $files = [];
        foreach ($this->report->years() as $year) {
            $rows = [];
            foreach ($this->report->texts($year) as $section => $body) {
                if ($body !== '') {
                    $rows[] = [MissionReport::SECTIONS[$section][0], $body];
                }
            }
            if ($rows !== []) {
                $files['contabilita-avanzata/relazione-di-missione-'.$year.'.csv'] = Csv::build(['Punto', 'Testo'], $rows);
            }
        }

        return $files;
    }
}
