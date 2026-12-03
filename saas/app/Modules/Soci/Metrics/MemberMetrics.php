<?php

declare(strict_types=1);

namespace App\Modules\Soci\Metrics;

use App\Modules\Ai\Contracts\MetricQuery;
use App\Modules\Ai\Contracts\MetricTable;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/** I calcoli delle metriche dei soci (domande sui dati): solo conteggi, mai persone. */
final readonly class MemberMetrics
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private MembershipService $memberships) {}

    /** Soci attivi alla fine di ogni anno fiscale (oggi, per quello in corso). */
    public function activeByYear(MetricQuery $q): MetricTable
    {
        $today = now()->toDateString();
        $rows = [];
        foreach ($q->years as $year) {
            $p = $q->fiscalPeriod($year);
            if ($p['from'] > $today) {
                continue;
            }
            $day = min($p['to'], $today);
            $rows[] = ['label' => self::yearLabel($year, $q), 'values' => [$this->memberships->activeCount($day)]];
        }

        return new MetricTable('Anno fiscale', ['Soci attivi'], $rows, MetricTable::COUNT, series: true, note: 'Soci attivi all\'ultimo giorno dell\'anno fiscale (oggi per l\'anno in corso).');
    }

    /** Nuovi soci per anno fiscale, dalla data di adesione. */
    public function newByYear(MetricQuery $q): MetricTable
    {
        $rows = [];
        foreach ($q->years as $year) {
            $p = $q->fiscalPeriod($year);
            $n = $this->connection()->table('app.people')->whereNull('deleted_at')
                ->whereIn('type', array_map(static fn (MemberType $t): string => $t->value, array_filter(MemberType::cases(), static fn (MemberType $t): bool => $t->isMember())))
                ->whereRaw('coalesce(joined_on, created_at::date) BETWEEN ?::date AND ?::date', [$p['from'], $p['to']])
                ->count();
            $rows[] = ['label' => self::yearLabel($year, $q), 'values' => [$n]];
        }

        return new MetricTable('Anno fiscale', ['Nuovi soci'], $rows, MetricTable::COUNT, series: true, note: 'Persone diventate socie nell\'anno (data di adesione).');
    }

    /** Soci attivi a una data, per tipo. */
    public function activeByType(MetricQuery $q): MetricTable
    {
        $counts = [];
        foreach ($this->connection()->table('app.people')->whereIn('id', $this->memberships->activeSubquery($q->date))
            ->groupBy('type')->selectRaw('type, count(*) AS n')->get() as $r) {
            $type = is_string($r->type ?? null) ? MemberType::tryFrom($r->type) : null;
            if ($type !== null) {
                $counts[$type->value] = ['label' => $type->label(), 'values' => [is_numeric($r->n ?? null) ? (int) $r->n : 0]];
            }
        }
        $rows = [];
        foreach (MemberType::cases() as $t) {
            if (isset($counts[$t->value])) {
                $rows[] = $counts[$t->value];
            }
        }

        return new MetricTable('Tipo di socio', ['Soci attivi'], $rows, MetricTable::COUNT, people: true, note: 'Soci attivi al '.date('d/m/Y', (int) strtotime($q->date)).'.');
    }

    /** «2025» o «2025/2026», come gli anni fiscali a schermo. */
    public static function yearLabel(int $year, MetricQuery $q): string
    {
        return $q->startMonth === 1 ? (string) $year : $year.'/'.($year + 1);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
