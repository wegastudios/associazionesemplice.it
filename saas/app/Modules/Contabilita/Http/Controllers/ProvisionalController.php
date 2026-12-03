<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\ProvisionalSettings;
use App\Modules\Contabilita\Fiscal\ProvisionalStatement;
use App\Modules\Contabilita\Rules\BudgetRules;
use App\Modules\Contabilita\Rules\ProvisionalRules;
use App\Modules\Core\Contracts\Input;
use App\Modules\Documenti\Contracts\Csv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Rendiconto provvisorio (add-on Fiscale, dal plugin WatchPage). Le rotte stanno dietro `addon:provisional_statement`. */
final readonly class ProvisionalController
{
    public function __construct(private ProvisionalStatement $statement, private ProvisionalSettings $settings) {}

    public function index(Request $request): Response
    {
        $s = $this->statement->status();
        $year = is_numeric($request->query('anno')) ? (int) $request->query('anno') : null;
        $labels = BudgetRules::statusLabels();

        return Inertia::render('Contabilita/RendicontoProvvisorio', [
            'status' => $s === null ? null : [
                'year' => $s['year'], 'from' => self::d($s['from']), 'to' => self::d($s['to']), 'today' => self::d($s['today']),
                'elapsed_days' => $s['elapsed_days'], 'total_days' => $s['total_days'], 'completed_months' => $s['completed_months'],
                'provisional' => $s['provisional'] === null ? null : self::sums($s['provisional']),
                'provisional_to' => $s['provisional_to'] === null ? null : self::d($s['provisional_to']),
                'month' => self::sums($s['month']), 'month_from' => self::d($s['month_from']),
                'to_date' => self::sums($s['to_date']),
                'projection' => ['income' => Money::format($s['projection']['income']), 'expense' => Money::format($s['projection']['expense']),
                    'result' => Money::format($s['projection']['income'] - $s['projection']['expense']), 'negative' => $s['projection']['income'] < $s['projection']['expense']],
                'enough' => $s['enough'],
                'alerts' => array_map(static fn (array $a): array => ['title' => ProvisionalRules::title($a['kind']), 'message' => ProvisionalRules::message($a), 'kind' => $a['kind']], $s['alerts']),
                'budget' => $s['budget'] === null ? null : [
                    'id' => $s['budget']['id'], 'title' => $s['budget']['title'], 'approved' => $s['budget']['status'] === BudgetRules::APPROVED,
                    'income' => Money::format($s['budget']['income']), 'expense' => Money::format($s['budget']['expense']),
                    'share_income' => Money::format($s['budget']['share_income']), 'share_expense' => Money::format($s['budget']['share_expense']),
                ],
                'rows' => array_map(static fn (array $r): array => [
                    'name' => is_string($r['name'] ?? null) ? $r['name'] : '', 'type' => $r['type'] ?? '',
                    'planned' => Money::format(is_int($r['planned'] ?? null) ? $r['planned'] : 0), 'actual' => Money::format(is_int($r['actual'] ?? null) ? $r['actual'] : 0),
                    'status_label' => $labels[is_string($r['status'] ?? null) ? $r['status'] : ''] ?? '', 'status' => $r['status'] ?? '',
                ], $s['rows']),
            ],
            'snapshots' => array_map(static fn (array $x): array => [
                'month' => $x['month'], 'month_income' => Money::format($x['month_income']), 'month_expense' => Money::format($x['month_expense']),
                'ytd_income' => Money::format($x['ytd_income']), 'ytd_expense' => Money::format($x['ytd_expense']),
                'ytd_result' => Money::format($x['ytd_income'] - $x['ytd_expense']), 'negative' => $x['ytd_income'] < $x['ytd_expense'],
                'rebuilt' => $x['source'] === 'rebuilt',
            ], $this->statement->snapshots($year ?? $s['year'] ?? null)),
            'snapshotYears' => $this->statement->snapshotYears(),
            'snapshotYear' => $year ?? $s['year'] ?? null,
            'settings' => array_map(static fn (string $k, array $def): array => ['key' => $k] + $def, array_keys(ProvisionalSettings::DEFS), ProvisionalSettings::DEFS),
            'values' => $this->settings->all(),
            'canSettings' => $request->user()?->can('org.settings') ?? false,
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (ProvisionalSettings::DEFS as $key => $def) {
            $rules[$key] = ['required', 'integer', 'between:'.$def['min'].','.$def['max']];
        }
        $data = Input::of($request->validate($rules));
        $values = [];
        foreach (array_keys(ProvisionalSettings::DEFS) as $key) {
            $v = Input::raw($data, $key);
            $values[$key] = is_numeric($v) ? (int) $v : 0;
        }
        $this->settings->save($values);

        return back()->with('success', 'Impostazioni salvate.');
    }

    /** Lo storico delle situazioni di fine mese in CSV (colonne del plugin, BalanceWatch::snapshots_csv). */
    public function export(?int $year = null): HttpResponse
    {
        $rows = [];
        foreach (array_reverse($this->statement->snapshots($year)) as $x) {
            $rows[] = [(string) $x['fiscal_year'], $x['month'], Money::plain($x['month_income']), Money::plain($x['month_expense']),
                Money::plain($x['ytd_income']), Money::plain($x['ytd_expense']), Money::plain($x['ytd_income'] - $x['ytd_expense']),
                $x['planned_income'] === null ? '' : Money::plain($x['planned_income']), $x['planned_expense'] === null ? '' : Money::plain($x['planned_expense']),
                $x['source'] === 'monthly' ? 'fine mese' : 'ricostruita', $x['created_at']];
        }
        $csv = Csv::build(['Anno fiscale', 'Mese', 'Entrate del mese', 'Uscite del mese', 'Entrate dall\'inizio dell\'anno', 'Uscite dall\'inizio dell\'anno',
            'Risultato dall\'inizio dell\'anno', 'Entrate previste (anno)', 'Uscite previste (anno)', 'Origine', 'Salvata il'], $rows);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="situazione-mensile'.($year === null ? '' : '-'.$year).'.csv"']);
    }

    /**
     * @param  array{income: int, expense: int, result: int}  $s
     * @return array{income: string, expense: string, result: string, negative: bool}
     */
    private static function sums(array $s): array
    {
        return ['income' => Money::format($s['income']), 'expense' => Money::format($s['expense']), 'result' => Money::format($s['result']), 'negative' => $s['result'] < 0];
    }

    private static function d(string $date): string
    {
        return date('d/m/Y', (int) strtotime($date));
    }
}
