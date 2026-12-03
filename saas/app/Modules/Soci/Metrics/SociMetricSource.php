<?php

declare(strict_types=1);

namespace App\Modules\Soci\Metrics;

use App\Modules\Ai\Contracts\DefinedMetric;
use App\Modules\Ai\Contracts\MetricQuery;
use App\Modules\Ai\Contracts\MetricSource;
use App\Modules\Ai\Contracts\MetricTable;
use App\Modules\Core\Contracts\Ability;

/** Metriche dei soci per le domande sui dati (saas/docs/AI.md). */
final readonly class SociMetricSource implements MetricSource
{
    public function __construct(private MemberMetrics $m) {}

    public function metrics(): array
    {
        return [
            new DefinedMetric('members.active', 'Soci attivi', 'Numero di soci attivi (tessera valida o fondatori) alla fine di ogni anno fiscale; per l\'anno in corso, oggi.', Ability::ViewPeople, ['years'], fn (MetricQuery $q): MetricTable => $this->m->activeByYear($q)),
            new DefinedMetric('members.new', 'Nuovi soci', 'Numero di persone diventate socie in ogni anno fiscale (data di adesione).', Ability::ViewPeople, ['years'], fn (MetricQuery $q): MetricTable => $this->m->newByYear($q)),
            new DefinedMetric('members.by_type', 'Soci attivi per tipo', 'Soci attivi a una data, divisi per tipo (fondatore, ordinario, volontario).', Ability::ViewPeople, ['date'], fn (MetricQuery $q): MetricTable => $this->m->activeByType($q)),
        ];
    }
}
