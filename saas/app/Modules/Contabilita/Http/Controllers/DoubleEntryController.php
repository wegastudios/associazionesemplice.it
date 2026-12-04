<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Advanced\AssetRegister;
use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Advanced\DoubleEntryCsv;
use App\Modules\Contabilita\Advanced\FinancialStatements;
use App\Modules\Contabilita\Advanced\ManualEntries;
use App\Modules\Contabilita\Advanced\MemberReceivables;
use App\Modules\Contabilita\Advanced\StartBalances;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Rules\AssetRules;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Contabilita\Rules\EntryTemplates;
use App\Modules\Core\Contracts\Input;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Partita doppia (add-on Contabilità avanzata, fase F1): piano dei conti, conti delle categorie, libro giornale,
 * mastrino e bilancio di verifica. Le rotte stanno dietro `addon:double_entry`.
 *
 * @phpstan-import-type Entry from DoubleEntry
 */
final readonly class DoubleEntryController
{
    public function __construct(
        private DoubleEntry $ledger,
        private ManualEntries $manual,
        private AssetRegister $assets,
        private StartBalances $start,
        private FinancialStatements $statements,
        private MemberReceivables $receivables,
    ) {}

    public function index(Request $request): Response
    {
        $years = array_column($this->ledger->bookYears(), 'year');
        $asked = $request->query('anno');
        $year = is_numeric($asked) && in_array((int) $asked, $years, true) ? (int) $asked : ($years[0] ?? null);
        $month = $request->query('mese');
        $month = is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1 ? $month : '';
        $account = $request->query('conto');
        $names = $this->ledger->names();
        $account = is_string($account) && isset($names[$account]) ? $account : null;
        $journal = $year === null ? [] : $this->ledger->journal($year);
        $trial = $year === null ? null : $this->ledger->trialBalance($year, $journal);
        $months = [];
        foreach ($journal as $e) {
            $months[substr($e['date'], 0, 7)] = true;
        }

        return Inertia::render('Contabilita/PartitaDoppia', [
            'year' => $year,
            'years' => $years,
            'month' => $month,
            'months' => array_map(static fn (string $m): array => ['value' => $m, 'label' => self::monthLabel($m)], array_keys($months)),
            'journal' => self::entries($journal, $month, $names),
            'trial' => $trial === null ? null : [
                'rows' => array_map(static fn (array $r): array => [
                    'code' => $r['code'], 'name' => $r['name'], 'nature' => ChartRules::NATURE_LABELS[$r['nature']] ?? '',
                    'debit' => Money::format($r['debit']), 'credit' => Money::format($r['credit']), 'balance' => Money::format($r['balance']),
                ], $trial['rows']),
                'debit' => Money::format($trial['debit']), 'credit' => Money::format($trial['credit']), 'balanced' => $trial['balanced'],
                'result' => Money::format($trial['result']), 'surplus' => $trial['result'] >= 0,
            ],
            'account' => $account,
            'accountName' => $account === null ? null : $names[$account],
            'ledger' => $account === null || $year === null ? [] : array_map(static fn (array $l): array => [
                'date' => self::d($l['date']), 'ref' => $l['ref'], 'description' => $l['description'], 'detail' => $l['detail'],
                'debit' => $l['debit'] === 0 ? '' : Money::format($l['debit']), 'credit' => $l['credit'] === 0 ? '' : Money::format($l['credit']), 'balance' => Money::format($l['balance']),
            ], $this->ledger->ledger($year, $account)),
            'chart' => array_map(static fn (array $a): array => $a + ['sub' => ! ChartRules::exists($a['code']), 'economic' => ChartRules::isEconomic($a['code'])], $this->ledger->chart()),
            'sections' => ChartRules::SECTIONS,
            'natures' => ChartRules::NATURE_LABELS,
            'categories' => array_map(static fn (array $c): array => $c + ['default_name' => $names[ChartRules::defaultFor($c['kind'], $c['income'])] ?? ''], $this->ledger->categories()),
            'yearOpen' => $year !== null && $this->ledger->fiscalYear($year)['status'] === 'open',
            'yearEnd' => $year === null ? null : $this->ledger->fiscalYear($year)['ends_on'],
            'templates' => array_map(static fn (array $t): array => ['label' => $t['label'], 'hint' => $t['hint'], 'economic' => $t['economic']], EntryTemplates::all()),
            'manual' => $year === null ? [] : array_map(static fn (array $e): array => [
                'id' => $e['id'], 'date' => self::d($e['date']), 'description' => $e['description'], 'reverse_next' => $e['reverse_next'], 'voided' => $e['voided'],
                'template' => $e['template'] === 'member_receivable_loss' ? 'Perdita sul credito di una quota' : (EntryTemplates::get($e['template'])['label'] ?? 'Scrittura libera'),
                'lines' => array_map(static fn (array $l): array => ['code' => $l['code'], 'name' => $names[$l['code']] ?? $l['code'], 'detail' => $l['detail'],
                    'debit' => $l['debit'] === 0 ? '' : Money::format($l['debit']), 'credit' => $l['credit'] === 0 ? '' : Money::format($l['credit'])], $e['lines']),
            ], $this->manual->list($year)),
            'proposals' => $year === null ? [] : array_map(static fn (array $p): array => [
                'key' => $p['key'], 'label' => $p['label'], 'name' => $p['name'], 'code' => $p['code'], 'amount' => Money::format($p['cents']), 'done' => $p['done'],
            ], $this->manual->proposals($year)),
            // Quote dei soci ancora da incassare (F): elenco da scegliere e crediti già registrati, con lo stato.
            'dues' => $year === null ? null : [
                'label' => $this->receivables->label($year),
                'code' => $this->duesCode(),
                'candidates' => array_map(static fn (array $c): array => ['person_id' => $c['person_id'], 'name' => $c['name'], 'amount' => $c['cents'] > 0 ? Money::plain($c['cents']) : ''],
                    $this->receivables->candidates($year)),
                'rows' => array_map(static fn (array $r): array => ['name' => $r['name'], 'amount' => Money::format($r['cents']), 'paid' => $r['paid'], 'lost' => $r['lost']], $this->receivables->rows($year)),
            ],
            'assetKinds' => array_map(static fn (array $k): array => ['label' => $k['label'], 'rate' => self::percent($k['rate_bp'])], AssetRules::kinds()),
            'assets' => $year === null ? [] : array_map(static fn (array $a): array => [
                'id' => $a['id'], 'name' => $a['name'], 'kind' => AssetRules::kind($a['kind'])['label'] ?? $a['kind'], 'acquired_on' => self::d($a['acquired_on']),
                'disposed_on' => $a['disposed_on'] === null ? null : self::d($a['disposed_on']), 'linked' => $a['linked'], 'donated' => $a['donated'], 'cost' => Money::format($a['cost']),
                'rate' => self::percent($a['rate_bp']).($a['method'] === AssetRules::DECLINING ? ' sul residuo, quote decrescenti' : '').($a['half_first'] ? ' (metà il primo anno)' : ''), 'quota' => Money::format($a['quota']), 'fund' => Money::format($a['fund']), 'residual' => Money::format($a['residual']),
            ], $this->assets->register($year)),
            'smallThreshold' => Money::plain($this->assets->smallThreshold()),
            'linkable' => $year === null ? [] : array_map(static fn (array $t): array => ['id' => $t['id'], 'label' => self::d($t['date']).' · '.($t['description'] !== '' ? $t['description'] : 'Spesa').' · '.Money::format($t['net'])],
                $this->assets->linkable($year)),
            'startYear' => $this->ledger->startYear(),
            'startEditable' => $this->start->editable(),
            'allYears' => array_column($this->ledger->years(), 'year'),
            'startLines' => array_map(static fn (array $l): array => ['code' => $l['code'], 'debit' => $l['debit'] === 0 ? '' : Money::plain($l['debit']),
                'credit' => $l['credit'] === 0 ? '' : Money::plain($l['credit']), 'detail' => $l['detail']], $this->ledger->startLines()),
            'balanceSheet' => $year === null ? null : self::sheet($this->statements->balanceSheet($year)),
            'operating' => $year === null ? null : self::operating($this->statements->operatingStatement($year)),
            'statementsFrozen' => $year !== null && $this->statements->frozen($year),
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
        ]);
    }

    /** Primo anno della partita doppia e stato patrimoniale di partenza. */
    public function saveStart(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'lines' => ['present', 'array', 'max:'.StartBalances::MAX_LINES],
            'lines.*.code' => ['nullable', 'string', 'max:24'],
            'lines.*.debit' => ['nullable', 'string', 'max:20'],
            'lines.*.credit' => ['nullable', 'string', 'max:20'],
            'lines.*.detail' => ['nullable', 'string', 'max:120'],
        ]));
        $lines = [];
        foreach (Input::rows($data, 'lines') as $i => $l) {
            $debit = self::cents($l['debit'] ?? null);
            $credit = self::cents($l['credit'] ?? null);
            if ($debit === null || $credit === null) {
                return back()->with('error', 'Riga '.($i + 1).': importo non valido.');
            }
            $lines[] = ['code' => is_string($l['code'] ?? null) ? $l['code'] : '', 'debit' => $debit, 'credit' => $credit, 'detail' => is_string($l['detail'] ?? null) ? $l['detail'] : ''];
        }
        $year = is_numeric($data['year'] ?? null) ? (int) $data['year'] : 0;

        return $this->attempt(fn () => $this->start->save($year, $lines), 'Partenza della partita doppia salvata.');
    }

    /**
     * @param  array{assets: list<array{key: string, label: string, rows: list<array{code: string, name: string, current: int, previous: int|null}>, current: int, previous: int|null}>, liabilities: list<array{key: string, label: string, rows: list<array{code: string, name: string, current: int, previous: int|null}>, current: int, previous: int|null}>, total_assets: int, total_liabilities: int, previous_assets: int|null, previous_liabilities: int|null, has_previous: bool}  $s
     * @return array<string, mixed>
     */
    private static function sheet(array $s): array
    {
        return [
            'assets' => array_map(self::section(...), $s['assets']), 'liabilities' => array_map(self::section(...), $s['liabilities']),
            'total_assets' => Money::format($s['total_assets']), 'total_liabilities' => Money::format($s['total_liabilities']),
            'previous_assets' => self::m($s['previous_assets']), 'previous_liabilities' => self::m($s['previous_liabilities']),
            'balanced' => $s['total_assets'] === $s['total_liabilities'], 'has_previous' => $s['has_previous'],
        ];
    }

    /**
     * @param  array{key: string, label: string, rows: list<array{code: string, name: string, current: int, previous: int|null}>, current: int, previous: int|null}  $s
     * @return array<string, mixed>
     */
    private static function section(array $s): array
    {
        return ['key' => $s['key'], 'label' => $s['label'], 'rows' => array_map(self::row(...), $s['rows']), 'current' => Money::format($s['current']), 'previous' => self::m($s['previous'])];
    }

    /**
     * @param  array{code: string, name: string, current: int, previous: int|null}  $r
     * @return array{code: string, name: string, current: string, previous: string|null}
     */
    private static function row(array $r): array
    {
        return ['code' => $r['code'], 'name' => $r['name'], 'current' => Money::format($r['current']), 'previous' => self::m($r['previous'])];
    }

    /**
     * @param  array{areas: list<array{key: string, label: string, costs: list<array{code: string, name: string, current: int, previous: int|null}>, revenues: list<array{code: string, name: string, current: int, previous: int|null}>, costs_total: int, revenues_total: int, result: int, previous_result: int|null}>, before_taxes: int, taxes: int, result: int, previous_result: int|null, has_previous: bool}  $o
     * @return array<string, mixed>
     */
    private static function operating(array $o): array
    {
        return [
            'areas' => array_map(static fn (array $a): array => ['key' => $a['key'], 'label' => $a['label'], 'costs' => array_map(self::row(...), $a['costs']), 'revenues' => array_map(self::row(...), $a['revenues']),
                'costs_total' => Money::format($a['costs_total']), 'revenues_total' => Money::format($a['revenues_total']), 'result' => Money::format($a['result']), 'previous_result' => self::m($a['previous_result'])], $o['areas']),
            'before_taxes' => Money::format($o['before_taxes']), 'taxes' => Money::format($o['taxes']), 'result' => Money::format($o['result']), 'surplus' => $o['result'] >= 0,
            'previous_result' => self::m($o['previous_result']), 'has_previous' => $o['has_previous'],
        ];
    }

    private static function m(?int $cents): ?string
    {
        return $cents === null ? null : Money::format($cents);
    }

    /** Un bene nuovo del registro dei cespiti: dalla spesa della prima nota, o di prima del gestionale con l'ammortamento già fatto. */
    public function addAsset(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', 'string', 'max:30'],
            'rate' => ['required', 'string', 'max:8'],
            'half_first' => ['nullable', 'boolean'],
            'cost_code' => ['required', 'string', 'max:24'],
            'tx_id' => ['nullable', 'uuid'],
            'cost' => ['nullable', 'string', 'max:20'],
            'acquired_on' => ['nullable', 'string', 'max:10'],
            'prior' => ['nullable', 'string', 'max:20'],
            'method' => ['nullable', 'string', 'in:straight,declining'],
            'donated' => ['nullable', 'boolean'],
        ]));
        $rate = self::cents(Input::optionalString($data, 'rate'));
        $cost = self::cents(Input::optionalString($data, 'cost'));
        $prior = self::cents(Input::optionalString($data, 'prior'));
        if ($rate === null || $cost === null || $prior === null) {
            return back()->with('error', 'Aliquota o importi non validi.');
        }

        return $this->attempt(fn () => $this->assets->add(Input::string($data, 'name'), Input::string($data, 'kind'), $rate, Input::bool($data, 'half_first', false), Input::string($data, 'cost_code'),
            Input::optionalString($data, 'tx_id'), $cost, Input::optionalString($data, 'acquired_on') ?? '', $prior, Input::optionalString($data, 'method') ?? AssetRules::STRAIGHT, Input::bool($data, 'donated', false)), 'Bene aggiunto al registro dei cespiti.');
    }

    public function disposeAsset(Request $request, string $asset): RedirectResponse
    {
        $data = Input::of($request->validate(['date' => ['nullable', 'string', 'max:10']]));
        $date = Input::optionalString($data, 'date');
        $date = $date === null || $date === '' ? null : $date;

        return $this->attempt(fn () => $this->assets->dispose($asset, $date), $date === null ? 'Dismissione tolta.' : 'Bene dismesso.');
    }

    /** La soglia dei beni di piccolo valore dell'ente (di partenza 516,46 €). */
    public function smallThreshold(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['threshold' => ['required', 'string', 'max:20']]));
        $cents = Money::parse(Input::optionalString($data, 'threshold') ?? '');
        if ($cents === null) {
            return back()->with('error', 'Soglia dei beni di piccolo valore non valida.');
        }

        return $this->attempt(fn () => $this->assets->saveSmallThreshold($cents), 'Soglia dei beni di piccolo valore salvata.');
    }

    public function removeAsset(string $asset): RedirectResponse
    {
        return $this->attempt(fn () => $this->assets->remove($asset), 'Bene tolto dal registro.');
    }

    /** Un'aliquota in centesimi di punto come «15,5%». */
    private static function percent(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, ',', ''), '0'), ',').'%';
    }

    /** Una scrittura da modello (modello, conto economico, importo) o libera (righe in dare e in avere). */
    public function addEntry(Request $request, int $year): RedirectResponse
    {
        $data = Input::of($request->validate([
            'template' => ['required', 'string', 'max:30'],
            'date' => ['required', 'string', 'max:10'],
            'description' => ['nullable', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:24'],
            'amount' => ['nullable', 'string', 'max:20'],
            'reverse_next' => ['nullable', 'boolean'],
            'lines' => ['nullable', 'array', 'max:'.ManualEntries::MAX_LINES],
            'lines.*.code' => ['nullable', 'string', 'max:24'],
            'lines.*.debit' => ['nullable', 'string', 'max:20'],
            'lines.*.credit' => ['nullable', 'string', 'max:20'],
            'lines.*.detail' => ['nullable', 'string', 'max:120'],
        ]));
        $template = Input::string($data, 'template');
        $date = Input::string($data, 'date');
        $description = Input::optionalString($data, 'description') ?? '';
        if ($template !== EntryTemplates::FREE) {
            $cents = Money::parse(Input::optionalString($data, 'amount'));
            if ($cents === null) {
                return back()->with('error', 'Importo non valido.');
            }

            return $this->attempt(fn () => $this->manual->addFromTemplate($year, $date, $description, $template, Input::optionalString($data, 'code') ?? '', $cents), 'Scrittura registrata.');
        }
        $lines = [];
        foreach (Input::rows($data, 'lines') as $i => $l) {
            $debit = self::cents($l['debit'] ?? null);
            $credit = self::cents($l['credit'] ?? null);
            if ($debit === null || $credit === null) {
                return back()->with('error', 'Riga '.($i + 1).': importo non valido.');
            }
            $lines[] = ['code' => is_string($l['code'] ?? null) ? $l['code'] : '', 'debit' => $debit, 'credit' => $credit, 'detail' => is_string($l['detail'] ?? null) ? $l['detail'] : ''];
        }

        return $this->attempt(fn () => $this->manual->addFree($year, $date, $description, $lines, Input::bool($data, 'reverse_next', false)), 'Scrittura registrata.');
    }

    public function voidEntry(string $entry): RedirectResponse
    {
        return $this->attempt(fn () => $this->manual->void($entry), 'Scrittura annullata.');
    }

    /** Quote dei soci ancora da incassare (F): registra i crediti scelti, una scrittura per socio. */
    public function dues(Request $request, int $year): RedirectResponse
    {
        $data = Input::of($request->validate([
            'code' => ['required', 'string', 'max:24'],
            'rows' => ['required', 'array', 'max:2000'],
            'rows.*.person_id' => ['required', 'uuid'],
            'rows.*.amount' => ['required', 'string', 'max:20'],
        ]));
        $chosen = [];
        foreach (Input::rows($data, 'rows') as $r) {
            $cents = Money::parse(is_string($r['amount'] ?? null) ? $r['amount'] : null);
            if ($cents === null || ! is_string($r['person_id'] ?? null)) {
                return back()->with('error', 'Importo non valido.');
            }
            $chosen[$r['person_id']] = $cents;
        }

        return $this->attempt(fn () => $this->receivables->book($year, Input::string($data, 'code'), $chosen), count($chosen) === 1 ? 'Registrata la quota da incassare.' : 'Registrate '.count($chosen).' quote da incassare.');
    }

    /** Assestamento guidato: registra i risconti scelti. */
    public function adjust(Request $request, int $year): RedirectResponse
    {
        $data = Input::of($request->validate(['keys' => ['required', 'array', 'max:200'], 'keys.*' => ['string', 'max:80']]));
        $raw = Input::raw($data, 'keys');
        $keys = [];
        foreach (is_array($raw) ? $raw : [] as $k) {
            if (is_string($k)) {
                $keys[] = $k;
            }
        }
        try {
            $made = $this->manual->acceptProposals($year, $keys);
        } catch (LedgerError $e) {
            return back()->with('error', $e->getMessage());
        }

        return $made === 0 ? back()->with('error', 'Nessuna proposta da registrare.') : back()->with('success', $made === 1 ? 'Registrato un risconto.' : 'Registrati '.$made.' risconti.');
    }

    /** Un importo facoltativo di una riga: vuoto = zero, null = non valido. */
    private static function cents(mixed $value): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return 0;
        }

        return is_string($value) ? Money::parse($value) : null;
    }

    public function categories(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['codes' => ['present', 'array', 'max:500'], 'codes.*' => ['nullable', 'string', 'max:24']]));
        $raw = Input::raw($data, 'codes');
        $codes = [];
        foreach (is_array($raw) ? $raw : [] as $id => $code) {
            if (is_string($id)) {
                $codes[$id] = is_string($code) ? $code : null;
            }
        }

        return $this->attempt(fn () => $this->ledger->saveCategories($codes), 'Conti delle categorie salvati.');
    }

    public function addSubaccount(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['parent' => ['required', 'string', 'max:20'], 'name' => ['required', 'string', 'max:120']]));

        return $this->attempt(fn () => $this->ledger->addSubaccount(Input::string($data, 'parent'), Input::string($data, 'name')), 'Sottoconto aggiunto.');
    }

    public function removeSubaccount(string $code): RedirectResponse
    {
        return $this->attempt(fn () => $this->ledger->removeSubaccount($code), 'Sottoconto tolto.');
    }

    /** Libro giornale, bilancio di verifica o mastrino (con «conto») dell'anno, in CSV. */
    public function export(Request $request, int $year, string $what): HttpResponse
    {
        $names = $this->ledger->names();
        try {
            $journal = $this->ledger->journal($year);
        } catch (LedgerError) {
            abort(404);
        }
        if ($what === 'giornale') {
            $csv = DoubleEntryCsv::journal($journal, $names);
            $file = 'libro-giornale-'.$year;
        } elseif ($what === 'verifica') {
            $csv = DoubleEntryCsv::trialBalance($this->ledger->trialBalance($year, $journal));
            $file = 'bilancio-di-verifica-'.$year;
        } elseif ($what === 'stato-patrimoniale') {
            $csv = DoubleEntryCsv::balanceSheet($this->statements->balanceSheet($year), $year);
            $file = 'stato-patrimoniale-'.$year;
        } elseif ($what === 'rendiconto-gestionale') {
            $csv = DoubleEntryCsv::operatingStatement($this->statements->operatingStatement($year), $year);
            $file = 'rendiconto-gestionale-'.$year;
        } else {
            $code = $request->query('conto');
            if (! is_string($code) || ! isset($names[$code])) {
                abort(404);
            }
            $csv = DoubleEntryCsv::ledger($this->ledger->ledger($year, $code));
            $file = 'mastrino-'.str_replace('.', '-', strtolower($code)).'-'.$year;
        }

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$file.'.csv"']);
    }

    /**
     * Le scritture per la pagina, del mese scelto o di tutto l'anno, numerate nell'ordine dell'anno.
     *
     * @param  list<Entry>  $journal
     * @param  array<string, string>  $names
     * @return list<array{n: int, date: string, ref: string, description: string, source: string, lines: list<array{code: string, name: string, detail: string, debit: string, credit: string}>}>
     */
    private static function entries(array $journal, string $month, array $names): array
    {
        $out = [];
        foreach ($journal as $i => $e) {
            if ($month !== '' && ! str_starts_with($e['date'], $month)) {
                continue;
            }
            $lines = [];
            foreach ($e['lines'] as $l) {
                $lines[] = ['code' => $l['code'], 'name' => $names[$l['code']] ?? $l['code'], 'detail' => $l['detail'],
                    'debit' => $l['debit'] === 0 ? '' : Money::format($l['debit']), 'credit' => $l['credit'] === 0 ? '' : Money::format($l['credit'])];
            }
            $out[] = ['n' => $i + 1, 'date' => self::d($e['date']), 'ref' => $e['ref'], 'description' => $e['description'], 'source' => $e['source'], 'lines' => $lines];
        }

        return $out;
    }

    private static function monthLabel(string $month): string
    {
        $names = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

        return ($names[(int) substr($month, 5, 2) - 1] ?? '').' '.substr($month, 0, 4);
    }

    /** Il conto di ricavo proposto per le quote da incassare: quello della categoria delle quote associative. */
    private function duesCode(): string
    {
        foreach ($this->ledger->categories() as $c) {
            if ($c['kind'] === 'membership' && $c['income']) {
                return $c['code'];
            }
        }

        return '';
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
