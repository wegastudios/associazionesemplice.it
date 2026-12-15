<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Metrics;

use App\Modules\Ai\Contracts\DefinedMetric;
use App\Modules\Ai\Contracts\MetricQuery;
use App\Modules\Ai\Contracts\MetricSource;
use App\Modules\Ai\Contracts\MetricTable;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/**
 * Metriche di corsi ed eventi per le domande sui dati (saas/docs/AI.md). Seguono l'anno delle attività: l'anno N è quello
 * la cui etichetta comincia con N («2025» o «2025/2026»).
 */
final readonly class ActivityMetricSource implements MetricSource
{
    public function __construct(private ActivityService $activities, private DatabaseManager $db, private OrgContext $context) {}

    public function metrics(): array
    {
        return [
            new DefinedMetric('activities.count', 'Corsi ed eventi', 'Numero di corsi e di eventi organizzati in ogni anno delle attività.', Ability::ViewActivities, ['years'], fn (MetricQuery $q): MetricTable => $this->count($q)),
            new DefinedMetric('activities.participants', 'Iscritti per attività', 'Numero di iscritti o prenotati di ogni corso o evento in un anno delle attività.', Ability::ViewActivities, ['year'], fn (MetricQuery $q): MetricTable => $this->participants($q)),
        ];
    }

    private function count(MetricQuery $q): MetricTable
    {
        $labels = $this->labels();
        $counts = [];
        foreach ($this->db->connection($this->context->require()->connection)->table('app.activities')
            ->whereIn('social_year', array_values($labels))->groupBy('social_year', 'kind')->selectRaw('social_year, kind, count(*) AS n')->get() as $r) {
            if (is_string($r->social_year ?? null) && is_string($r->kind ?? null)) {
                $side = $r->kind === 'course' ? 0 : 1;
                $counts[$r->social_year][$side] = ($counts[$r->social_year][$side] ?? 0) + (is_numeric($r->n ?? null) ? (int) $r->n : 0);
            }
        }
        $rows = [];
        foreach ($q->years as $year) {
            if (isset($labels[$year])) {
                $label = $labels[$year];
                $rows[] = ['label' => $label, 'values' => [$counts[$label][0] ?? 0, $counts[$label][1] ?? 0]];
            }
        }

        return new MetricTable('Anno delle attività', ['Corsi', 'Eventi'], $rows, MetricTable::COUNT, series: true);
    }

    private function participants(MetricQuery $q): MetricTable
    {
        $label = $this->labels()[$q->year] ?? null;
        $rows = [];
        foreach ($label === null ? [] : $this->activities->forYear($label) as $a) {
            $rows[] = ['label' => $a['name'].' ('.$a['kind'].')', 'values' => [$a['participants']]];
        }

        return new MetricTable('Attività', ['Iscritti'], $rows, MetricTable::COUNT, people: true, note: $label === null ? 'Nessuna attività in quell\'anno.' : 'Anno delle attività '.$label.'.');
    }

    /** @return array<int, string> anno di inizio => etichetta */
    private function labels(): array
    {
        $out = [];
        foreach ($this->activities->years() as $label) {
            if (preg_match('/^(\d{4})/', $label, $m) === 1) {
                $out[(int) $m[1]] = $label;
            }
        }

        return $out;
    }
}
