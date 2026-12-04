<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Budget\BudgetService;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\FundYearClose;
use App\Modules\Contabilita\Rules\BudgetRules;
use App\Modules\Contabilita\Rules\ProvisionalRules;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Rendiconto provvisorio (add-on Fiscale, dal plugin BalanceWatch): la situazione dell'anno fiscale in corso a fine del
 * mese scorso, il mese in corso, la stima di fine anno con gli avvisi, il confronto con la quota del preventivo, e la
 * situazione salvata a ogni fine mese. Le somme seguono il rendiconto per cassa: movimenti non annullati, giroconti
 * esclusi, storni tolti dalla loro entrata, rimborsi pagati dai fondi esclusi e accantonamenti dei fondi (meno il
 * liberato) tra le uscite. Le regole pure stanno in {@see ProvisionalRules}.
 *
 * @phpstan-import-type Alert from ProvisionalRules
 *
 * @phpstan-type Sums array{income: int, expense: int, result: int}
 * @phpstan-type Snapshot array{fiscal_year: int, month: string, month_income: int, month_expense: int, ytd_income: int, ytd_expense: int, planned_income: int|null, planned_expense: int|null, source: string, created_at: string}
 */
final readonly class ProvisionalStatement
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private AddOns $features,
        private FiscalYearService $years,
        private FundYearClose $funds,
        private BudgetService $budgets,
        private ProvisionalSettings $settings,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::ProvisionalStatement);
    }

    /**
     * Entrate e uscite nel periodo.
     *
     * @return Sums
     */
    public function totals(string $from, string $to): array
    {
        $sum = ['income' => 0, 'expense' => 0];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT CASE WHEN t.reversal THEN 'income' ELSE t.type END AS side,
                   coalesce(sum(CASE WHEN t.reversal THEN -t.amount_cents ELSE t.amount_cents END), 0) AS cents
            FROM app.transactions t
            WHERE t.voided_at IS NULL AND t.type IN ('income', 'expense') AND t.tx_date BETWEEN ?::date AND ?::date
              AND NOT EXISTS (SELECT 1 FROM app.fund_entries fe WHERE fe.org_id = t.org_id AND fe.tx_id = t.id AND fe.kind = 'payout')
            GROUP BY side
        SQL, [$from, $to]) as $r) {
            if (is_object($r) && is_string($r->side ?? null) && isset($sum[$r->side]) && is_numeric($r->cents ?? null)) {
                $sum[$r->side] = (int) $r->cents;
            }
        }
        $f = $this->funds->inPeriod($from, $to);
        $sum['expense'] += $f['accrued'] - $f['released'] + $f['excess'];

        return $sum + ['result' => $sum['income'] - $sum['expense']];
    }

    /**
     * L'anno fiscale che contiene la data, senza crearlo.
     *
     * @return array{year: int, starts_on: string, ends_on: string, status: string}|null
     */
    public function yearOf(string $date): ?array
    {
        foreach ($this->years->all() as $fy) {
            if ($fy['starts_on'] <= $date && $fy['ends_on'] >= $date) {
                return $fy;
            }
        }

        return null;
    }

    /**
     * La situazione dell'anno fiscale in corso (null se l'anno non esiste ancora).
     *
     * @return array{year: int, from: string, to: string, today: string, elapsed_days: int, total_days: int, completed_months: int, provisional: Sums|null, provisional_to: string|null, rows: list<array<string, mixed>>, month: Sums, month_from: string, to_date: Sums, budget: array{id: string, title: string, status: string, income: int, expense: int, share_income: int, share_expense: int}|null, projection: array{income: int, expense: int}, enough: bool, alerts: list<Alert>}|null
     */
    public function status(?string $today = null): ?array
    {
        $today ??= $this->today();
        $fy = $this->yearOf($today);
        if ($fy === null) {
            return null;
        }
        $from = $fy['starts_on'];
        $to = $fy['ends_on'];
        $done = ProvisionalRules::completedMonths($today, $from);
        $elapsed = ProvisionalRules::daysBetween($from, $today);
        $total = ProvisionalRules::daysBetween($from, $to);
        $monthFrom = max($from, substr($today, 0, 7).'-01');
        $provisional = null;
        $provisionalTo = null;
        $rows = [];
        $budget = $this->budgetFor($fy['year']);
        if ($done > 0) {
            $provisionalTo = (new DateTimeImmutable(substr($today, 0, 7).'-01'))->modify('-1 day')->format('Y-m-d');
            $provisional = $this->totals($from, $provisionalTo);
            if ($budget !== null) {
                $rows = $this->budgets->compare($budget['id'], $provisionalTo, $done)['rows'];
            }
        }
        $toDate = $this->totals($from, $today);
        $projection = ProvisionalRules::projection($toDate['income'], $toDate['expense'], $elapsed, $total);
        $enough = ProvisionalRules::enoughData($elapsed, $this->settings->get('provisional_min_months'));
        $alerts = $enough && $this->settings->on('provisional_alerts')
            ? ProvisionalRules::alerts($projection['income'], $projection['expense'], $this->settings->get('provisional_over_pct'), $this->settings->get('provisional_surplus_pct'))
            : [];

        return [
            'year' => $fy['year'], 'from' => $from, 'to' => $to, 'today' => $today,
            'elapsed_days' => $elapsed, 'total_days' => $total, 'completed_months' => $done,
            'provisional' => $provisional, 'provisional_to' => $provisionalTo, 'rows' => $rows,
            'month' => $this->totals($monthFrom, $today), 'month_from' => $monthFrom, 'to_date' => $toDate,
            'budget' => $budget === null ? null : $budget + ['share_income' => ProvisionalRules::plannedShare($budget['income'], $done), 'share_expense' => ProvisionalRules::plannedShare($budget['expense'], $done)],
            'projection' => $projection, 'enough' => $enough, 'alerts' => $alerts,
        ];
    }

    /** @return list<Alert> gli avvisi di oggi (vuoti se spenti, se i dati non bastano o se l'anno non c'è) */
    public function alerts(): array
    {
        return $this->status()['alerts'] ?? [];
    }

    /** @return list<Snapshot> le situazioni salvate di un anno fiscale (o di tutti), dalla più recente */
    public function snapshots(?int $year = null): array
    {
        $q = $this->connection()->table('app.balance_snapshots')->orderByDesc('month');
        if ($year !== null) {
            $q->where('fiscal_year', $year);
        }
        $n = static fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;
        $out = [];
        foreach ($q->get() as $s) {
            $out[] = [
                'fiscal_year' => $n($s->fiscal_year ?? null) ?? 0, 'month' => is_string($s->month ?? null) ? $s->month : '',
                'month_income' => $n($s->month_income_cents ?? null) ?? 0, 'month_expense' => $n($s->month_expense_cents ?? null) ?? 0,
                'ytd_income' => $n($s->ytd_income_cents ?? null) ?? 0, 'ytd_expense' => $n($s->ytd_expense_cents ?? null) ?? 0,
                'planned_income' => $n($s->planned_income_cents ?? null), 'planned_expense' => $n($s->planned_expense_cents ?? null),
                'source' => is_string($s->source ?? null) ? $s->source : 'monthly', 'created_at' => is_string($s->created_at ?? null) ? substr($s->created_at, 0, 16) : '',
            ];
        }

        return $out;
    }

    /** @return list<int> anni fiscali con almeno una situazione salvata, dal più recente */
    public function snapshotYears(): array
    {
        return array_values(array_map(static fn (mixed $y): int => is_numeric($y) ? (int) $y : 0,
            $this->connection()->table('app.balance_snapshots')->distinct()->orderByDesc('fiscal_year')->pluck('fiscal_year')->all()));
    }

    /**
     * Salva le situazioni dei mesi conclusi che mancano nell'anno fiscale in corso e, nel primo mese di un anno nuovo,
     * quelli che mancano dell'anno appena finito. Una situazione salvata non si ricalcola.
     *
     * @return int quante ne ha salvate
     */
    public function takeMissing(?string $today = null): int
    {
        $today ??= $this->today();
        $fy = $this->yearOf($today);
        $current = substr($today, 0, 7);
        $todo = [];
        if ($fy !== null) {
            foreach (ProvisionalRules::months($fy['starts_on']) as $m) {
                if ($m < $current) {
                    $todo[] = [$fy, $m];
                }
            }
        }
        // Appena finito un anno fiscale: i suoi mesi che mancano (di solito solo l'ultimo).
        $prev = $this->yearOf((new DateTimeImmutable($current.'-01'))->modify('-1 day')->format('Y-m-d'));
        if ($prev !== null && ($fy === null || $prev['year'] !== $fy['year'])) {
            foreach (ProvisionalRules::months($prev['starts_on']) as $m) {
                $todo[] = [$prev, $m];
            }
        }
        $n = 0;
        foreach ($todo as [$year, $month]) {
            $n += $this->snapshotMonth($year, $month, $today) ? 1 : 0;
        }

        return $n;
    }

    /** @param array{year: int, starts_on: string, ends_on: string, status: string} $fy */
    private function snapshotMonth(array $fy, string $month, string $today): bool
    {
        $c = $this->connection();
        if ($c->table('app.balance_snapshots')->where('fiscal_year', $fy['year'])->where('month', $month)->exists()) {
            return false;
        }
        [$mFrom, $mTo] = ProvisionalRules::monthRange($month);
        $mFrom = max($mFrom, $fy['starts_on']);
        $mTo = min($mTo, $fy['ends_on']);
        $cell = $this->totals($mFrom, $mTo);
        $ytd = $this->totals($fy['starts_on'], $mTo);
        $budget = $this->budgetFor($fy['year']);
        $id = (string) Str::uuid();
        $c->table('app.balance_snapshots')->insert([
            'org_id' => $this->context->require()->id, 'id' => $id, 'fiscal_year' => $fy['year'], 'month' => $month,
            'month_income_cents' => $cell['income'], 'month_expense_cents' => $cell['expense'],
            'ytd_income_cents' => $ytd['income'], 'ytd_expense_cents' => $ytd['expense'],
            'planned_income_cents' => $budget['income'] ?? null, 'planned_expense_cents' => $budget['expense'] ?? null,
            // Oltre la prima settimana dopo la fine del mese la situazione è una ricostruzione.
            'source' => ProvisionalRules::daysBetween($mTo, $today) > 8 ? 'rebuilt' : 'monthly',
        ]);
        $this->audit->record('balance.snapshot', 'app.balance_snapshots', $id, ['year' => $fy['year'], 'month' => $month]);

        return true;
    }

    /** Il lavoro periodico di un'associazione: le situazioni di fine mese, se l'add-on e l'impostazione sono accesi. */
    public function snapshotJob(): int
    {
        return $this->enabled() && $this->settings->on('provisional_snapshots') ? $this->takeMissing() : 0;
    }

    /** @return array{id: string, title: string, status: string, income: int, expense: int}|null il preventivo dell'anno, se l'add-on c'è */
    private function budgetFor(int $year): ?array
    {
        if (! $this->features->enabled(Feature::Budget)) {
            return null;
        }
        $b = $this->budgets->byYear($year);
        if ($b === null) {
            return null;
        }
        $income = 0;
        $expense = 0;
        foreach ($this->budgets->lines($b['id']) as $l) {
            if ($l['type'] === BudgetRules::INCOME) {
                $income += $l['planned'];
            } else {
                $expense += $l['planned'];
            }
        }

        return ['id' => $b['id'], 'title' => $b['title'], 'status' => $b['status'], 'income' => $income, 'expense' => $expense];
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
