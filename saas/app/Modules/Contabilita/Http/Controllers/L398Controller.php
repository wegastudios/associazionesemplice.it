<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\L398Service;
use App\Modules\Contabilita\Rules\L398Rules;
use App\Modules\Core\Contracts\Input;
use App\Modules\Documenti\Contracts\Csv;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Regime della L. 398/1991 (add-on Fiscale). Le rotte stanno dietro `addon:l398`. */
final readonly class L398Controller
{
    public function __construct(private L398Service $l398) {}

    public function index(Request $request): Response
    {
        $thisYear = (int) now('Europe/Rome')->format('Y');
        $asked = $request->query('anno');
        $asked = is_numeric($asked) ? (int) $asked : 0;
        $year = $asked >= 2000 && $asked <= $thisYear ? $asked : $thisYear;
        $y = $this->l398->year($year);
        $labels = L398Rules::kindLabels();
        $since = $this->l398->since();

        return Inertia::render('Contabilita/Regime398', [
            'eligible' => $this->l398->eligible(),
            'since' => $since,
            'sinceLabel' => $since === null ? null : self::d($since),
            'year' => $year,
            'years' => range($thisYear, max(2000, $thisYear - 5)),
            'kinds' => $labels,
            'categories' => $this->l398->categories(),
            'months' => array_map(static fn (array $m): array => [
                'month' => $m['month'], 'label' => $m['label'], 'in_regime' => $m['in_regime'],
                'taxable' => Money::format($m['taxable']), 'vat' => Money::format($m['vat']),
                'cumulative' => Money::format($m['cumulative']),
                'by_kind' => array_values(array_map(static fn (string $k, array $s): array => ['kind' => $labels[$k] ?? $k, 'taxable' => Money::format($s['taxable']), 'vat' => Money::format($s['vat'])], array_keys($m['kinds']), $m['kinds'])),
            ], $y['months']),
            'quarters' => array_map(static fn (array $q): array => [
                'quarter' => $q['quarter'], 'in_regime' => $q['in_regime'], 'due' => self::d($q['due']),
                'paid_on' => $q['paid_on'] === null ? null : self::d($q['paid_on']), 'ended' => $q['ended'],
            ], $y['quarters']),
            'proceeds' => Money::format($y['proceeds']),
            'cap' => Money::format($y['limits']['cap']),
            'previousCap' => Money::format($y['previous_limits']['cap']),
            'counter' => $y['counter'],
            'dismissed' => $y['dismissed'],
            'warnFrom' => Money::format($y['limits']['warn']),
            'fixedFrom' => Money::format($y['limits']['fixed']),
            'percent' => $y['limits']['cap'] > 0 ? (int) floor(max(0, $y['proceeds']) * 100 / $y['limits']['cap']) : 100,
            'endsFrom' => $y['ends_from'],
            'previous' => Money::format($y['previous']),
            'previousCounter' => $y['previous_counter'],
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
            'canSettings' => $request->user()?->can('org.settings') ?? false,
        ]);
    }

    public function option(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['since' => ['nullable', 'string', 'max:10']]));
        $since = Input::optionalString($data, 'since');

        return $this->attempt(fn () => $this->l398->saveOption($since), $since === null || $since === '' ? 'Regime L.398 tolto.' : 'Opzione per la L.398 salvata.');
    }

    public function categories(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['kinds' => ['present', 'array', 'max:500'], 'kinds.*' => ['nullable', 'string', 'max:20']]));
        $raw = Input::raw($data, 'kinds');
        $kinds = [];
        foreach (is_array($raw) ? $raw : [] as $id => $kind) {
            if (is_string($id)) {
                $kinds[$id] = is_string($kind) ? $kind : null;
            }
        }

        return $this->attempt(fn () => $this->l398->saveCategories($kinds), 'Tipi di provento salvati.');
    }

    /** Chiude per l'anno l'avviso dei 300.000 € (non quello dei 380.000 €). */
    public function dismiss(int $year): RedirectResponse
    {
        return $this->attempt(fn () => $this->l398->dismissWarning($year), 'Avviso chiuso per il '.$year.'.');
    }

    public function paid(Request $request, int $year, int $quarter): RedirectResponse
    {
        $data = Input::of($request->validate(['paid_on' => ['nullable', 'string', 'max:10']]));
        $date = Input::optionalString($data, 'paid_on');

        return $this->attempt(fn () => $this->l398->paid($year, $quarter, $date), $date === null || $date === '' ? 'Versamento tolto.' : 'Versamento registrato.');
    }

    /** Il prospetto dell'anno in CSV (D.M. 11/2/1997), con i proventi per tipo. */
    public function export(int $year): HttpResponse
    {
        $labels = L398Rules::kindLabels();
        $rows = [];
        foreach ($this->l398->year($year)['months'] as $m) {
            foreach ($m['kinds'] as $kind => $s) {
                $rows[] = [$m['month'], $labels[$kind] ?? $kind, Money::plain($s['taxable']), Money::plain($s['vat']), $m['in_regime'] ? 'sì' : 'no'];
            }
        }
        $csv = Csv::build(['Mese', 'Tipo di provento', 'Proventi', 'IVA', 'In regime'], $rows);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="prospetto-legge-398-'.$year.'.csv"']);
    }

    private static function d(string $date): string
    {
        return date('d/m/Y', (int) strtotime($date));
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
