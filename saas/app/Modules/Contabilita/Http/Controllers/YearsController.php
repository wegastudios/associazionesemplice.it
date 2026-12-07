<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\YearCloseConfirm;
use App\Modules\Contabilita\Contracts\YearCloseNote;
use App\Modules\Contabilita\Export\StatementPdf;
use App\Modules\Contabilita\Fiscal\AccountingViews;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Contabilita\Ledger\StatementSnapshots;
use App\Modules\Contabilita\Rules\FundYears;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Esercizi (chiusura e riapertura) e rendiconto per cassa. */
final readonly class YearsController
{
    public function __construct(
        private FiscalYearService $years,
        private StatementSnapshots $statements,
        private FundService $funds,
    ) {}

    public function statement(Request $request, ?int $year = null): Response
    {
        $years = $this->years->all();
        $year ??= $years[0]['year'] ?? (int) now()->format('Y');

        try {
            $result = $this->statements->forYear($year);
            $s = $result['statement'];
        } catch (LedgerError) {
            abort(404);
        }
        $money = static fn (array $lines): array => array_map(
            static fn (array $l): array => $l + ['amount' => Money::format(is_int($l['cents'] ?? null) ? $l['cents'] : 0)],
            array_filter($lines, is_array(...)),
        );

        $fundYears = [];
        foreach (FundYears::totals(array_values($this->funds->yearly())) as $y => $r) {
            $fundYears[] = ['year' => $y, 'accrued' => Money::format($r['accrued']), 'settled' => Money::format($r['settled']), 'unsettled' => Money::format($r['unsettled'])];
        }

        return Inertia::render('Contabilita/Rendiconto', [
            'years' => $years,
            'statement' => [
                'year' => $s['year'],
                'starts_on' => date('d/m/Y', (int) strtotime($s['starts_on'])),
                'ends_on' => date('d/m/Y', (int) strtotime($s['ends_on'])),
                'status' => $s['status'],
                'income' => $money($s['income']),
                'expense' => $money($s['expense']),
                'net_note' => ($s['net_of_reversals'] ?? false) ? StatementPdf::NET_OF_REVERSALS : null, // sotto le entrate, come nel PDF
                'totals' => array_map(Money::format(...), $s['totals']),
                'accounts' => array_map(static fn (array $a): array => [
                    'name' => $a['name'], 'opening' => Money::format($a['opening']), 'closing' => Money::format($a['closing']),
                ], $s['accounts']),
            ],
            'source' => $result['source'],
            'version' => $result['version'],
            'versions' => array_map(static fn (array $v): array => [
                'version' => $v['version'], 'date' => date('d/m/Y H:i', (int) strtotime($v['created_at'])), 'superseded' => $v['superseded'],
            ], $this->statements->versions($year)),
            'canClose' => $request->user()?->can('accounting.close') ?? false,
            // Fondi per i rimborsi (E4): accantonati nell'anno, nota per il commercialista, fondi per anno, blocco della chiusura.
            'funds' => self::fundsNote($s['funds'] ?? null),
            'fundYears' => $fundYears,
            // Regola dei fondi (QA-4): sotto i conti, di cui vincolato nei fondi, con il saldo dall'anno prima.
            'fundsBound' => ! isset($s['funds']['bound']) ? null : [
                'opening' => Money::format($this->funds->boundAt(date('Y-m-d', (int) strtotime($s['starts_on'].' -1 day')))),
                'closing' => Money::format($s['funds']['bound']),
            ],
            // Cassa e competenza (Fiscalità): la scelta dell'ente, la vista per cassa pura e il raccordo.
            'views' => self::views($s['year'], $request->user()?->can('org.settings') ?? false),
            // Avvisi informativi dei moduli prima di chiudere (non bloccano).
            'closeNotes' => $s['status'] === 'closed' || ! ($request->user()?->can('accounting.close') ?? false) ? [] : self::closeNotes($s['year'], $s['starts_on'], $s['ends_on']),
            'closeBlocks' => $s['status'] === 'closed' || ! ($request->user()?->can('accounting.close') ?? false) ? [] : self::closeBlocks($s['year']),
            // Cose da confermare con una spunta per chiudere comunque (E9c: rimborsi non documentati).
            'closeConfirms' => $s['status'] === 'closed' || ! ($request->user()?->can('accounting.close') ?? false) ? [] : self::closeConfirms($s['year']),
        ]);
    }

    /**
     * Cassa e competenza (Fiscalità, 4/12/2026): null con la funzione spenta.
     *
     * @return array{cash_only: bool, can_change: bool, cash: array{income: string, expense: string, result: string}|null, reconciliation: array{cash: string, lines: list<array{label: string, amount: string}>, accrual: string}|null}|null
     */
    private static function views(int $year, bool $canChange): ?array
    {
        $views = app(AccountingViews::class);
        if (! $views->enabled()) {
            return null;
        }
        if ($views->cashOnly()) {
            return ['cash_only' => true, 'can_change' => $canChange, 'cash' => null, 'reconciliation' => null];
        }
        $cash = app(StatementService::class)->forYear($year, true);
        $r = $views->reconciliation($year);

        return ['cash_only' => false, 'can_change' => $canChange,
            'cash' => ['income' => Money::format($cash['totals']['income']), 'expense' => Money::format($cash['totals']['expense']), 'result' => Money::format($cash['totals']['result'])],
            'reconciliation' => ['cash' => Money::format($r['cash']), 'accrual' => Money::format($r['accrual']),
                'lines' => array_map(static fn (array $l): array => ['label' => $l['label'], 'amount' => Money::format($l['cents'])], $r['lines'])]];
    }

    /** «Gestione per cassa pura» (Fiscalità): scelta dell'ente. */
    public function cashBasis(Request $request): RedirectResponse
    {
        $views = app(AccountingViews::class);
        abort_unless($views->enabled(), 404);
        $data = Input::of($request->validate(['cash_only' => ['required', 'boolean']]));
        $views->setCashOnly(Input::bool($data, 'cash_only', false));

        return back()->with('success', 'Scelta salvata.');
    }

    /** @param  array{accrued: int, released: int}|null  $f */
    private static function fundsNote(?array $f): ?string
    {
        if ($f === null || ($f['accrued'] === 0 && $f['released'] === 0)) {
            return null;
        }

        return 'Le uscite comprendono i fondi accantonati nell\'anno ('.Money::format($f['accrued']).'), al netto di '.Money::format($f['released']).' liberati, anche se il rimborso non è ancora stato pagato; il pagamento del rimborso non si conta una seconda volta. Nota per il commercialista: nel rendiconto per cassa (Mod. D) le somme accantonate vanno considerate uscite solo quando il rimborso viene pagato: trovi il dettaglio nella tabella «Fondi per anno fiscale» qui sotto.';
    }

    /** @return list<string> gli avvisi dei moduli prima di chiudere l'anno */
    private static function closeNotes(int $year, string $from, string $to): array
    {
        $out = [];
        foreach (app()->tagged(YearCloseNote::TAG) as $n) {
            if ($n instanceof YearCloseNote) {
                $out = [...$out, ...$n->notes($year, $from, $to)];
            }
        }

        return $out;
    }

    /** @return list<string> i blocchi dei moduli prima di chiudere l'anno */
    private static function closeBlocks(int $year): array
    {
        $out = [];
        foreach (app()->tagged(YearCloseNote::TAG) as $n) {
            if ($n instanceof YearCloseNote) {
                $out = [...$out, ...$n->blockers($year)];
            }
        }

        return $out;
    }

    /** @return list<array{items: list<string>, label: string}> le conferme dei moduli prima di chiudere l'anno */
    private static function closeConfirms(int $year): array
    {
        $out = [];
        foreach (app()->tagged(YearCloseConfirm::CONFIRM_TAG) as $c) {
            if ($c instanceof YearCloseConfirm) {
                $items = $c->confirmations($year);
                if ($items !== []) {
                    $out[] = ['items' => $items, 'label' => $c->confirmLabel()];
                }
            }
        }

        return $out;
    }

    public function close(Request $request, int $year): RedirectResponse
    {
        $confirmed = $request->boolean('confirm_gaps');

        return $this->attempt(fn () => $this->years->close($year, $confirmed), "Anno fiscale {$year} chiuso: rendiconto e libro soci definitivi.");
    }

    public function reopen(Request $request, int $year): RedirectResponse
    {
        // Conferma esplicita: chi riapre scrive l'anno dell'esercizio.
        $data = Input::of($request->validate([
            'reason' => ['required', 'string', 'max:200'],
            'confirm_year' => ['required', 'integer', 'in:'.$year],
        ], ['confirm_year.in' => 'Per confermare scrivi l\'anno fiscale che riapri.', 'confirm_year.required' => 'Per confermare scrivi l\'anno fiscale che riapri.']));

        return $this->attempt(fn () => $this->years->reopen($year, Input::string($data, 'reason')), "Anno fiscale {$year} riaperto: rendiconto e libro soci tornano in bozza. Il motivo resta registrato.");
    }

    /** @param  callable(): mixed  $action */
    private function attempt(callable $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }
}
