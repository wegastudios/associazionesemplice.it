<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Export;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\VitaAssociativa\Services\MinuteService;

/** Il libro dei verbali nell'esportazione completa («cliente che va via»), con il testo intero. */
final readonly class VitaAssociativaDataExport implements DataExport
{
    public function __construct(private MinuteService $minutes) {}

    public function files(Operator $operator): array
    {
        if (! $operator->can(Ability::ViewPeople)) {
            return [];
        }
        $rows = [];
        foreach ($this->minutes->all() as $m) {
            $rows[] = [$m['number'], $m['kind_label'], $m['meeting_date'], $m['place'], $m['title'], $m['attendees'], $m['agenda'], $m['body'], $m['approved_on'] ?? ''];
        }

        return $rows === [] ? [] : ['vita-associativa/verbali.csv' => Csv::build(['Numero', 'Tipo', 'Data', 'Luogo', 'Titolo', 'Presenti', 'Ordine del giorno', 'Testo', 'Approvato il'], $rows)];
    }
}
