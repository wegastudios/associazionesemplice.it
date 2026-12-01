<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Rules\FundWatchRules;
use App\Modules\Contabilita\Watch\Approvals;
use App\Modules\Contabilita\Watch\Discrepancies;
use App\Modules\Contabilita\Watch\ExpenseFundService;
use App\Modules\Contabilita\Watch\FundReconciliation;
use App\Modules\Contabilita\Watch\WatchSettings;
use App\Modules\Contabilita\Watch\YearEndCheck;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Spese e fondi» (dal plugin, Rendiconto provvisorio e Conti e fondi di Pro Fiscale, passi E9b-E9c): spese documentate
 * non rimborsate, fondi non documentati, volontari in credito, attribuzioni recenti, quadratura per persona, discrepanze di
 * fine anno e impostazioni. Spento con SAAS_FUND_WATCH (o con i fondi spenti): 404.
 */
final readonly class FundWatchController
{
    public function __construct(
        private ExpenseFundService $expenses,
        private FundReconciliation $reconciliation,
        private Discrepancies $discrepancies,
        private Approvals $approvals,
        private WatchSettings $settings,
        private YearEndCheck $yearEnd,
        private FiscalYearService $years,
    ) {}

    public function index(Request $request): Response
    {
        $this->enabled();
        $years = $this->years->all();
        $current = $this->yearEnd->yearOf(now('Europe/Rome')->toDateString()) ?? ($years[0]['year'] ?? (int) now('Europe/Rome')->format('Y'));
        $known = array_column($years, 'year');
        $wanted = $request->integer('anno', $current);
        $reconYear = in_array($wanted, $known, true) ? $wanted : $current;
        $money = Money::format(...);
        $date = static fn (string $d): string => strlen($d) >= 10 ? (new DateTimeImmutable(substr($d, 0, 10)))->format('d/m/Y') : $d;
        $coverage = $this->expenses->coverage();
        $candidates = array_values(array_filter($coverage, static fn (array $f): bool => $f['missing'] > 0));
        $notice = $this->yearEnd->notice();

        return Inertia::render('Contabilita/SpeseFondi', [
            'uncovered' => array_map(static fn (array $r): array => ['id' => $r['id'], 'date' => $date($r['tx_date']), 'person' => $r['person'], 'description' => $r['description'],
                'amount' => $money($r['amount_cents']), 'remaining' => $money($r['remaining'])], $this->expenses->uncoveredExpenses()),
            'unassigned' => array_map(static fn (array $r): array => ['id' => $r['id'], 'date' => $date($r['tx_date']), 'description' => $r['description'],
                'amount' => $money($r['amount_cents']), 'reason' => $r['reason']], $this->expenses->unassignedExpenses()),
            'candidates' => array_map(static fn (array $f): array => ['id' => $f['id'], 'label' => self::fundOption($f)], $candidates),
            'undocumented' => array_map(static fn (array $f): array => ['id' => $f['id'], 'name' => $f['name'], 'state' => $f['closed_at'] === null ? 'aperto' : 'liquidato',
                'accrued' => $money($f['accrued']), 'documented' => $money($f['documented']), 'missing' => $money($f['missing'])], $candidates),
            'credits' => array_map(static fn (array $c): array => ['name' => $c['name'], 'accrued' => $money($c['accrued']), 'documented' => $money($c['documented']),
                'credit' => $money($c['credit'])], $this->expenses->credits()),
            'recent' => array_map(static fn (array $r): array => ['tx_id' => $r['tx_id'], 'date' => $date($r['tx_date']), 'description' => $r['description'],
                'amount' => $money($r['amount_cents']), 'parts' => implode(' + ', array_map(static fn (array $p): string => $p['fund'].' ('.$money($p['cents']).', '
                    .($p['source'] === ExpenseFundService::AUTO ? 'automatica' : 'a mano').')', $r['parts']))], $this->expenses->recent(20)),
            'recon' => [
                'year' => $reconYear,
                'years' => array_values(array_map(static fn (array $y): int => $y['year'], array_slice($years, 0, 6))),
                'rows' => array_map(static fn (array $r): array => ['name' => $r['name'], 'reimbursed' => $money($r['reimbursed']), 'documented' => $money($r['documented']),
                    'diff' => $money($r['diff']), 'status' => $r['status'], 'label' => FundWatchRules::statusLabel($r['status'])], $this->reconciliation->rows($reconYear)),
            ],
            'discrepancyYear' => $current,
            'discrepancies' => array_map(static fn (array $d): array => ['kind' => $d['kind'], 'label' => Approvals::LABELS[$d['kind']] ?? $d['kind'], 'ref' => $d['ref'],
                'cents' => $d['cents'], 'amount' => $money($d['cents']), 'desc' => $d['desc'] !== '' ? $d['desc'] : '—', 'url' => $d['url'], 'approved' => $d['approved'],
                'approval' => $d['approval'] === null ? null : ['id' => $d['approval']['id'], 'date' => $date($d['approval']['approved_at']),
                    'year' => $d['approval']['fiscal_year'], 'note' => $d['approval']['note']]], $this->discrepancies->all($current)),
            'notice' => $notice === null ? null : ['phase' => $notice['phase'], 'end' => $date($notice['end']), 'items' => $notice['items']],
            'settings' => array_map(static fn (string $key, array $def): array => ['key' => $key, 'label' => $def['label'], 'unit' => $def['unit'], 'min' => $def['min'],
                'max' => $def['max'], 'what' => $def['what']], array_keys(WatchSettings::DEFS), WatchSettings::DEFS),
            'values' => $this->settings->all(),
            'canEdit' => ($request->user()?->can('accounting.edit') ?? false),
            'canSettings' => $request->user()?->can('org.settings') ?? false,
        ]);
    }

    public function attach(Request $request): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['tx_id' => ['required', 'uuid'], 'fund_id' => ['required', 'string', 'max:40']]));
        $fund = Input::string($data, 'fund_id');
        if ($fund === 'none') { // «Nessun fondo»: la spesa senza beneficiario esce dall'elenco e non si attribuisce più
            return $this->attempt(function () use ($data): string {
                $this->expenses->markNone(Input::string($data, 'tx_id'));

                return 'Spesa segnata: nessun fondo.';
            });
        }
        if (! Str::isUuid($fund)) {
            throw ValidationException::withMessages(['fund_id' => 'Fondo non trovato.']);
        }

        return $this->attempt(fn (): string => 'Spesa attribuita al fondo per '.Money::format($this->expenses->attach(Input::string($data, 'tx_id'), $fund)).'.');
    }

    public function undo(string $transaction): RedirectResponse
    {
        $this->enabled();

        return $this->attempt(fn (): string => $this->expenses->undo($transaction) > 0
            ? 'Attribuzione annullata: la spesa non viene riattribuita da sola.' : 'Nessuna attribuzione da annullare.');
    }

    public function approve(Request $request): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['kind' => ['required', Rule::in(array_keys(Approvals::LABELS))], 'ref' => ['required', 'string', 'max:64'],
            'cents' => ['required', 'integer', 'min:0', 'max:100000000000'], 'note' => ['nullable', 'string', 'max:255'], 'year' => ['required', 'integer', 'min:2000', 'max:2200']]));
        $cents = is_numeric($data['cents'] ?? null) ? (int) $data['cents'] : 0;
        $year = is_numeric($data['year'] ?? null) ? (int) $data['year'] : 0;

        return $this->attempt(function () use ($data, $cents, $year): string {
            $this->discrepancies->approve(Input::string($data, 'kind'), Input::string($data, 'ref'), $cents, Input::optionalString($data, 'note') ?? '', $year);

            return 'Discrepanza approvata: viene portata al nuovo anno e non fa più avvisi finché non cambia.';
        });
    }

    public function revoke(string $approval): RedirectResponse
    {
        $this->enabled();

        return $this->attempt(function () use ($approval): string {
            $this->approvals->revoke($approval);

            return 'Approvazione tolta: la discrepanza torna da verificare.';
        });
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->enabled();
        $rules = [];
        foreach (WatchSettings::DEFS as $key => $def) {
            $rules[$key] = ['required', 'integer', 'min:'.$def['min'], 'max:'.$def['max']];
        }
        $data = Input::of($request->validate($rules));
        $values = [];
        foreach (array_keys(WatchSettings::DEFS) as $key) {
            $values[$key] = is_numeric($data[$key] ?? null) ? (int) $data[$key] : WatchSettings::DEFS[$key]['default'];
        }
        $this->settings->save($values);

        return back()->with('status', 'Impostazioni salvate.');
    }

    public function export(Request $request, string $what): HttpResponse
    {
        $this->enabled();
        $year = $request->integer('anno', $this->yearEnd->yearOf(now('Europe/Rome')->toDateString()) ?? (int) now('Europe/Rome')->format('Y'));
        if ($what === 'quadratura-pdf') {
            return new HttpResponse($this->reconciliation->pdf($year, self::orgName()), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="rimborsi-e-spese-'.$year.'.pdf"',
                'Cache-Control' => 'no-store, private',
            ]);
        }
        [$name, $csv] = match ($what) {
            'spese' => ['spese-documentate-non-rimborsate.csv', $this->expenses->uncoveredCsv()],
            'fondi' => ['fondi-non-documentati.csv', $this->expenses->undocumentedCsv()],
            default => ['rimborsi-e-spese-'.$year.'.csv', $this->reconciliation->csv($year)],
        };

        return new HttpResponse($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @param  array{name: string, closed_at: string|null, missing: int}  $f */
    private static function fundOption(array $f): string
    {
        return $f['name'].($f['closed_at'] === null ? '' : ' (liquidato)').' — da documentare '.Money::format($f['missing']);
    }

    private static function orgName(): string
    {
        $org = app(OrgContext::class)->require();
        $name = app(DatabaseManager::class)->connection($org->connection)->table('app.orgs')->value('name');

        return is_string($name) ? $name : '';
    }

    /** @param  Closure(): string  $action */
    private function attempt(Closure $action): RedirectResponse
    {
        try {
            $message = $action();
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }

    private function enabled(): void
    {
        abort_unless($this->expenses->enabled(), 404);
    }
}
