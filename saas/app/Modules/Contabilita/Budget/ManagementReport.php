<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Budget;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Rules\BudgetRules;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Report di gestione (add-on Tesoreria, dal plugin ReportService e ReportsPage): due viste sugli stessi movimenti.
 *  - Conti e disponibilità: saldi di oggi, fondi accantonati e disponibilità reale (saldi meno fondi).
 *  - Anno fiscale per centro di costo: per ogni attività entrate, uscite e margine, più le entrate e le uscite generali,
 *    e il confronto con il preventivo approvato, se c'è.
 * Le somme seguono il rendiconto per cassa: movimenti non stornati, niente giroconti, storni tolti dagli incassi. Il
 * rendiconto (Mod. D) resta la sua pagina: questo è uno strumento di gestione, non un documento da depositare.
 *
 * @phpstan-type Liquidity array{accounts: list<array{name: string, type: string, closed: bool, cents: int}>, balances: int, funds: int|null, available: int}
 * @phpstan-type CostCenter array{activity_id: string|null, name: string, income: int, expense: int, margin: int}
 * @phpstan-type YearReport array{year: int, centers: list<CostCenter>, general: CostCenter, totals: array{income: int, expense: int, result: int}, budget: array{id: string, status: string, income_planned: int, expense_planned: int, result_planned: int, over: int}|null}
 */
final readonly class ManagementReport
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Ledger $ledger,
        private FundService $funds,
        private Activities $activities,
        private BudgetService $budgets,
    ) {}

    /** @return Liquidity */
    public function liquidity(): array
    {
        $balances = $this->ledger->balances();
        $accounts = [];
        foreach ($this->connection()->table('app.accounts')->orderByRaw('closed_at IS NOT NULL')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'type', 'closed_at']) as $a) {
            $id = is_string($a->id ?? null) ? $a->id : '';
            $cents = $balances[$id] ?? 0;
            $closed = ($a->closed_at ?? null) !== null;
            if ($closed && $cents === 0) {
                continue; // conto chiuso e a zero: non dice niente
            }
            $accounts[] = ['name' => is_string($a->name ?? null) ? $a->name : '', 'type' => is_string($a->type ?? null) ? $a->type : 'other', 'closed' => $closed, 'cents' => $cents];
        }
        $total = array_sum(array_column($accounts, 'cents'));
        $funds = $this->funds->enabled() ? $this->funds->total() : null;

        return ['accounts' => $accounts, 'balances' => $total, 'funds' => $funds, 'available' => $total - ($funds ?? 0)];
    }

    /** @return YearReport */
    public function year(int $year): array
    {
        $per = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT t.activity_id,
                   sum(CASE WHEN t.type = 'income' THEN t.amount_cents WHEN t.reversal THEN -t.amount_cents ELSE 0 END) AS income,
                   sum(CASE WHEN t.type = 'expense' AND NOT t.reversal THEN t.amount_cents ELSE 0 END) AS expense
            FROM app.transactions t
            WHERE t.fiscal_year = ? AND t.voided_at IS NULL AND t.type IN ('income', 'expense')
            GROUP BY t.activity_id
        SQL, [$year]) as $r) {
            if (! is_object($r)) {
                continue;
            }
            $key = is_string($r->activity_id ?? null) ? $r->activity_id : '';
            $per[$key] = ['income' => is_numeric($r->income ?? null) ? (int) $r->income : 0, 'expense' => is_numeric($r->expense ?? null) ? (int) $r->expense : 0];
        }
        $general = $per[''] ?? ['income' => 0, 'expense' => 0];
        unset($per['']);
        $names = $per === [] ? [] : $this->activities->names(array_map(strval(...), array_keys($per)));
        $centers = [];
        foreach ($per as $id => $v) {
            $centers[] = ['activity_id' => (string) $id, 'name' => $names[(string) $id] ?? 'Attività eliminata', 'income' => $v['income'], 'expense' => $v['expense'], 'margin' => $v['income'] - $v['expense']];
        }
        usort($centers, static fn (array $a, array $b): int => [$b['margin'], $a['name']] <=> [$a['margin'], $b['name']]);
        $income = array_sum(array_column($centers, 'income')) + $general['income'];
        $expense = array_sum(array_column($centers, 'expense')) + $general['expense'];

        $budget = null;
        $b = $this->budgets->byYear($year);
        if ($b !== null) {
            $t = BudgetRules::totals(array_map(static fn (array $l): array => ['type' => $l['type'], 'planned' => $l['planned'], 'actual' => 0], $this->budgets->lines($b['id'])));
            $budget = ['id' => $b['id'], 'status' => $b['status'], 'income_planned' => $t['income_planned'], 'expense_planned' => $t['expense_planned'],
                'result_planned' => $t['result_planned'], 'over' => $this->budgets->overCount($year)];
        }

        return [
            'year' => $year,
            'centers' => $centers,
            'general' => ['activity_id' => null, 'name' => 'Entrate e uscite generali', 'income' => $general['income'], 'expense' => $general['expense'], 'margin' => $general['income'] - $general['expense']],
            'totals' => ['income' => $income, 'expense' => $expense, 'result' => $income - $expense],
            'budget' => $budget,
        ];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
