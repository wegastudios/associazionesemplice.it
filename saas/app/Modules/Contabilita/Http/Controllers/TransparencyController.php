<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\TransparencyService;
use App\Modules\Contabilita\Rules\TransparencyRules;
use App\Modules\Core\Contracts\Input;
use App\Modules\Documenti\Contracts\Csv;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Trasparenza dei contributi pubblici, L. 124/2017 (add-on Fiscale). DA FAR CONTROLLARE AI CONSULENTI. */
final class TransparencyController
{
    public function __construct(private TransparencyService $transparency) {}

    public function index(Request $request): Response
    {
        $thisYear = (int) now('Europe/Rome')->format('Y');
        $asked = $request->query('anno');
        $asked = is_numeric($asked) ? (int) $asked : 0;
        $year = $asked >= 2000 && $asked <= $thisYear ? $asked : $thisYear - 1;
        $y = $this->transparency->year($year);

        return Inertia::render('Contabilita/Trasparenza', [
            'year' => $year,
            'years' => range($thisYear, max(2000, $thisYear - 5)),
            'categories' => $this->transparency->categories(),
            'rows' => array_map(static fn (array $r): array => ['date' => self::d($r['date']), 'description' => $r['description'], 'amount' => Money::format($r['amount'])], $y['rows']),
            'total' => Money::format($y['total']),
            'threshold' => Money::format($y['threshold']),
            'mustPublish' => $y['must_publish'],
            'due' => self::d($y['due']),
            'publishedOn' => $y['published_on'] === null ? null : self::d($y['published_on']),
            'warnDays' => TransparencyRules::WARN_DAYS,
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
        ]);
    }

    public function categories(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['ids' => ['present', 'array', 'max:500'], 'ids.*' => ['string', 'uuid']]));
        $raw = Input::raw($data, 'ids');
        $ids = array_values(array_filter(is_array($raw) ? $raw : [], 'is_string'));

        return $this->attempt(fn () => $this->transparency->saveCategories($ids), 'Voci dei contributi pubblici salvate.');
    }

    public function published(Request $request, int $year): RedirectResponse
    {
        $data = Input::of($request->validate(['published_on' => ['nullable', 'string', 'max:10']]));
        $date = Input::optionalString($data, 'published_on');

        return $this->attempt(fn () => $this->transparency->published($year, $date), $date === null || $date === '' ? 'Pubblicazione tolta.' : 'Pubblicazione segnata.');
    }

    /** I contributi dell'anno in CSV, per la pagina del sito (data, descrizione, importo). */
    public function export(int $year): HttpResponse
    {
        $rows = array_map(static fn (array $r): array => [$r['date'], $r['description'], Money::plain($r['amount'])], $this->transparency->year($year)['rows']);
        $csv = Csv::build(['Data dell\'incasso', 'Descrizione', 'Importo'], $rows);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="contributi-pubblici-'.$year.'.csv"']);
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
