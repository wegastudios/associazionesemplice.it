<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Budget\BudgetService;
use App\Modules\Contabilita\Budget\ManagementReport;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Rules\BudgetRules;
use App\Modules\Core\Contracts\Input;
use App\Modules\Documenti\Contracts\Csv;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Bilancio preventivo e report di gestione (add-on Tesoreria, dal plugin BudgetPage e ReportsPage). Le rotte stanno dietro
 * `addon:budget`: spente, rispondono 404.
 */
final readonly class BudgetController
{
    private const ACCOUNT_TYPES = ['cash' => 'Cassa', 'bank' => 'Banca', 'pos' => 'POS', 'other' => 'Altro'];

    public function __construct(
        private BudgetService $budgets,
        private ManagementReport $report,
        private FiscalYearService $years,
    ) {}

    public function index(Request $request, ?string $budget = null): Response
    {
        $all = $this->budgets->all();
        $current = $budget !== null ? ($this->budgets->get($budget) ?? abort(404)) : null;
        $labels = BudgetRules::statusLabels();
        $detail = null;
        if ($current !== null) {
            $cmp = $this->budgets->compare($current['id']);
            $planned = [];
            foreach ($this->budgets->lines($current['id']) as $l) {
                $planned[$l['category_id']] = ['amount' => Money::plain($l['planned']), 'notes' => $l['notes']];
            }
            $detail = $current + [
                'status_label' => BudgetRules::statuses()[$current['status']] ?? $current['status'],
                'approved_on_label' => $current['approved_on'] !== null ? date('d/m/Y', (int) strtotime($current['approved_on'])) : null,
                'rows' => array_map(static fn (array $r): array => [
                    'category_id' => $r['category_id'], 'name' => $r['name'], 'type' => $r['type'], 'notes' => $r['notes'],
                    'planned' => Money::format($r['planned']), 'actual' => Money::format($r['actual']), 'diff' => Money::format($r['diff']),
                    'negative' => $r['diff'] < 0, 'percent' => $r['percent'], 'status' => $r['status'], 'status_label' => $labels[$r['status']] ?? '',
                ], $cmp['rows']),
                'totals' => array_map(Money::format(...), $cmp['totals']),
                'planned' => $planned,
            ];
        }

        return Inertia::render('Contabilita/Preventivo', [
            'budgets' => array_map(fn (array $b): array => $b + ['status_label' => BudgetRules::statuses()[$b['status']] ?? $b['status']], $all),
            'budget' => $detail,
            'categories' => array_map(static fn (string $id, array $c): array => ['id' => $id, 'name' => $c['name'], 'type' => $c['type']],
                array_keys($cats = $this->budgets->categories()), $cats),
            'years' => array_column($this->years->all(), 'year'),
            'nextYear' => $this->suggestedYear($all),
            'today' => now('Europe/Rome')->toDateString(),
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'title' => ['nullable', 'string', 'max:190'], 'notes' => ['nullable', 'string', 'max:5000']]));
        try {
            $id = $this->budgets->save(null, self::int($data, 'year'), Input::optionalString($data, 'title') ?? '', Input::optionalString($data, 'notes') ?? '');
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['year' => $e->getMessage()]);
        }

        return redirect()->route('budgets.show', $id)->with('success', 'Preventivo creato: ora scrivi le voci.');
    }

    public function update(Request $request, string $budget): RedirectResponse
    {
        $data = Input::of($request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'title' => ['nullable', 'string', 'max:190'], 'notes' => ['nullable', 'string', 'max:5000']]));

        return $this->attempt(fn () => $this->budgets->save($budget, self::int($data, 'year'), Input::optionalString($data, 'title') ?? '', Input::optionalString($data, 'notes') ?? ''), 'Preventivo salvato.');
    }

    public function lines(Request $request, string $budget): RedirectResponse
    {
        $data = Input::of($request->validate(['amounts' => ['array', 'max:500'], 'amounts.*' => ['nullable', 'string', 'max:20'], 'notes' => ['array', 'max:500'], 'notes.*' => ['nullable', 'string', 'max:255']]));
        $amounts = Input::raw($data, 'amounts');
        $notes = Input::raw($data, 'notes');
        $amounts = is_array($amounts) ? $amounts : [];
        $notes = is_array($notes) ? $notes : [];

        return $this->attempt(fn () => $this->budgets->setLines($budget, $amounts, $notes), 'Voci salvate.');
    }

    public function copy(Request $request, string $budget): RedirectResponse
    {
        $data = Input::of($request->validate(['source' => ['required', 'in:budget,actual'], 'percent' => ['required', 'integer', 'between:-100,1000']]));
        $source = Input::string($data, 'source') === 'budget' ? 'budget' : 'actual';

        return $this->attempt(fn () => $this->budgets->copyFromPrevious($budget, $source, self::int($data, 'percent')), 'Voci copiate dall\'anno fiscale prima: controllale e salva.');
    }

    public function approve(Request $request, string $budget): RedirectResponse
    {
        $data = Input::of($request->validate(['approved_on' => ['required', 'date_format:Y-m-d'], 'approved_by' => ['nullable', 'string', 'max:255']]));

        return $this->attempt(fn () => $this->budgets->approve($budget, Input::string($data, 'approved_on'), Input::optionalString($data, 'approved_by') ?? ''), 'Preventivo approvato.');
    }

    public function reopen(string $budget): RedirectResponse
    {
        return $this->attempt(fn () => $this->budgets->reopen($budget), 'Preventivo riaperto: puoi modificare le voci.');
    }

    public function destroy(string $budget): RedirectResponse
    {
        try {
            $this->budgets->delete($budget);
        } catch (LedgerError $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('budgets')->with('success', 'Preventivo eliminato.');
    }

    /** Il confronto in CSV (colonne del plugin, Budget::csv). */
    public function export(string $budget): HttpResponse
    {
        $b = $this->budgets->get($budget) ?? abort(404);
        $cmp = $this->budgets->compare($b['id']);
        $labels = BudgetRules::statusLabels();
        $rows = [];
        foreach ($cmp['rows'] as $r) {
            $rows[] = [$r['name'], $r['type'] === BudgetRules::INCOME ? 'Entrata' : 'Uscita', Money::plain($r['planned']), Money::plain($r['actual']), Money::plain($r['diff']),
                $r['percent'] === null ? '' : $r['percent'].'%', $labels[$r['status']] ?? ''];
        }
        $t = $cmp['totals'];
        $rows[] = ['Totale entrate', '', Money::plain($t['income_planned']), Money::plain($t['income_actual']), '', '', ''];
        $rows[] = ['Totale uscite', '', Money::plain($t['expense_planned']), Money::plain($t['expense_actual']), '', '', ''];
        $rows[] = ['Risultato', '', Money::plain($t['result_planned']), Money::plain($t['result_actual']), '', '', ''];
        $csv = Csv::build(['Voce', 'Tipo', 'Preventivo '.$b['year'], 'Consuntivo', 'Differenza a favore', 'Consuntivo sul preventivo', 'Stato'], $rows);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="preventivo-'.$b['year'].'.csv"']);
    }

    public function report(?int $year = null): Response
    {
        $years = array_column($this->years->all(), 'year');
        $year ??= $years[0] ?? (int) now()->format('Y');
        if ($years !== [] && ! in_array($year, $years, true)) {
            abort(404);
        }
        $liq = $this->report->liquidity();
        $y = $this->report->year($year);
        $center = self::center(...);

        return Inertia::render('Contabilita/ReportGestione', [
            'years' => $years,
            'year' => $year,
            'liquidity' => [
                'accounts' => array_map(static fn (array $a): array => ['name' => $a['name'], 'type' => self::ACCOUNT_TYPES[$a['type']] ?? $a['type'], 'closed' => $a['closed'],
                    'amount' => Money::format($a['cents']), 'negative' => $a['cents'] < 0], $liq['accounts']),
                'balances' => Money::format($liq['balances']),
                'funds' => $liq['funds'] === null ? null : Money::format($liq['funds']),
                'available' => Money::format($liq['available']),
                'availableNegative' => $liq['available'] < 0,
            ],
            'centers' => array_map($center, $y['centers']),
            'general' => $center($y['general']),
            'totals' => array_map(Money::format(...), $y['totals']),
            'resultNegative' => $y['totals']['result'] < 0,
            'budget' => $y['budget'] === null ? null : [
                'id' => $y['budget']['id'],
                'approved' => $y['budget']['status'] === BudgetRules::APPROVED,
                'income_planned' => Money::format($y['budget']['income_planned']),
                'expense_planned' => Money::format($y['budget']['expense_planned']),
                'result_planned' => Money::format($y['budget']['result_planned']),
                'over' => $y['budget']['over'],
            ],
        ]);
    }

    /**
     * Anno proposto per un preventivo nuovo: il primo anno fiscale dopo l'ultimo preventivo, oppure l'anno in corso.
     *
     * @param  list<array{year: int}>  $all
     */
    private function suggestedYear(array $all): int
    {
        // Senza creare l'anno fiscale (yearFor lo creerebbe): quello che contiene oggi, altrimenti l'anno solare.
        $today = now('Europe/Rome')->toDateString();
        $current = (int) substr($today, 0, 4);
        foreach ($this->years->all() as $fy) {
            if ($fy['starts_on'] <= $today && $fy['ends_on'] >= $today) {
                $current = $fy['year'];
            }
        }
        $taken = array_column($all, 'year');
        $y = $current;
        while (in_array($y, $taken, true) && $y < 2100) {
            $y++;
        }

        return $y;
    }

    /**
     * @param  array{name: string, income: int, expense: int, margin: int}  $c
     * @return array{name: string, income: string, expense: string, margin: string, negative: bool}
     */
    private static function center(array $c): array
    {
        return ['name' => $c['name'], 'income' => Money::format($c['income']), 'expense' => Money::format($c['expense']),
            'margin' => Money::format($c['margin']), 'negative' => $c['margin'] < 0];
    }

    /** @param array<mixed> $data già validato come intero */
    private static function int(array $data, string $key): int
    {
        $v = Input::raw($data, $key);

        return is_numeric($v) ? (int) $v : 0;
    }

    /** @param Closure(): mixed $fn */
    private function attempt(Closure $fn, string $success): RedirectResponse
    {
        try {
            $fn();
        } catch (LedgerError $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $success);
    }
}
