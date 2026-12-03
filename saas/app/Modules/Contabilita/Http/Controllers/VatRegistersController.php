<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\VatRegisters;
use App\Modules\Contabilita\Rules\VatRules;
use App\Modules\Core\Contracts\Input;
use App\Modules\Documenti\Contracts\Csv;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Registri IVA e liquidazione (add-on Fiscale). Le rotte stanno dietro `addon:vat_registers`.
 *
 * @phpstan-import-type Line from VatRegisters
 * @phpstan-import-type Row from VatRegisters
 */
final readonly class VatRegistersController
{
    /** Le parti dell'indirizzo per scaricare i registri. */
    public const EXPORTS = ['vendite' => 'sales', 'corrispettivi' => 'fees', 'acquisti' => 'purchases', 'reverse-charge' => 'reverse_charge'];

    private const STATUS = [VatRegisters::CLOSED => 'chiusa', VatRegisters::TO_CLOSE => 'da chiudere', VatRegisters::RUNNING => 'in corso', VatRegisters::FUTURE => ''];

    public function __construct(private VatRegisters $vat) {}

    public function index(Request $request): Response
    {
        $years = $this->vat->years();
        $year = is_numeric($request->query('anno')) && in_array((int) $request->query('anno'), $years, true) ? (int) $request->query('anno') : ($years[0] ?? (int) date('Y'));
        $rows = $this->vat->settlements($year);
        $wanted = $request->query('periodo');
        $current = null;
        foreach ($rows as $r) {
            if ($r['period']['key'] === $wanted) {
                $current = $r;
                break;
            }
            if ($r['status'] !== VatRegisters::FUTURE) {
                $current = $r;
            }
        }
        $current ??= $rows[0] ?? abort(404);
        $registers = $this->vat->registers($current['period']['from'], $current['period']['to']);
        $y = $this->vat->year($year);

        return Inertia::render('Contabilita/RegistriIva', [
            'hasVat' => $this->vat->hasVat(),
            'years' => $years,
            'year' => $year,
            'regime' => $y['regime'],
            'opening' => Money::plain($y['opening']),
            'prorata' => $y['prorata'] === null ? '' : self::percent($y['prorata']),
            'regimes' => VatRules::regimeLabels(),
            'locked' => array_filter($rows, static fn (array $r): bool => $r['status'] === VatRegisters::CLOSED) !== [],
            'rows' => array_map(fn (array $r): array => $this->row($r), $rows),
            'period' => $current['period']['key'],
            'periodLabel' => $current['period']['label'],
            'registers' => [
                'sales' => self::register($registers['sales']),
                'fees' => self::register($registers['fees']),
                'purchases' => self::register($registers['purchases']),
                'reverse_charge' => ['lines' => self::lines($registers['reverse_charge']), 'summary' => []],
            ],
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
        ]);
    }

    public function year(Request $request, int $year): RedirectResponse
    {
        $data = Input::of($request->validate(['regime' => ['required', 'string', 'in:monthly,quarterly'], 'opening' => ['nullable', 'string', 'max:20']]));
        $raw = Input::optionalString($data, 'opening');
        $opening = $raw === null || trim($raw) === '' ? 0 : Money::parse($raw);

        if ($opening === null) {
            return back()->with('error', 'Credito di partenza non valido.');
        }
        $regime = Input::string($data, 'regime');

        return $this->attempt(fn () => $this->vat->saveYear($year, $regime, $opening), 'Impostazioni dell\'anno salvate.');
    }

    /** Il pro-rata dell'anno, in percentuale («60» o «60,5»); vuoto = nessun pro-rata. */
    public function prorata(Request $request, int $year): RedirectResponse
    {
        $data = Input::of($request->validate(['prorata' => ['nullable', 'string', 'max:8']]));
        $raw = trim(str_replace('%', '', Input::optionalString($data, 'prorata') ?? ''));
        $bp = $raw === '' ? null : Money::parse($raw);
        if ($raw !== '' && $bp === null) {
            return back()->with('error', 'Pro-rata non valido.');
        }

        return $this->attempt(fn () => $this->vat->saveProrata($year, $bp), $bp === null ? 'Pro-rata tolto.' : 'Pro-rata salvato.');
    }

    /** Una percentuale in centesimi di punto come «60,5%». */
    private static function percent(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, ',', ''), '0'), ',').'%';
    }

    /**
     * @param  list<Line>  $lines
     * @return array{lines: list<array<string, string|bool|null>>, summary: list<array<string, string>>}
     */
    private static function register(array $lines): array
    {
        $summary = [];
        foreach (VatRegisters::byRate($lines) as $s) {
            $summary[] = ['rate' => self::rate($s['rate']), 'taxable' => Money::format($s['taxable']), 'vat' => Money::format($s['vat']), 'deductible' => Money::format($s['deductible']), 'total' => Money::format($s['total'])];
        }

        return ['lines' => self::lines($lines), 'summary' => $summary];
    }

    /**
     * @param  list<Line>  $lines
     * @return list<array<string, string|bool|null>>
     */
    private static function lines(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $out[] = ['id' => $l['id'], 'date' => self::d($l['date']), 'ref' => $l['ref'], 'description' => $l['description'], 'rate' => self::rate($l['rate']),
                'taxable' => Money::format($l['taxable']), 'vat' => Money::format($l['vat']), 'deductible' => Money::format($l['deductible']), 'partial' => $l['deductible'] !== $l['vat'],
                'total' => Money::format($l['total']), 'credit_note' => $l['credit_note']];
        }

        return $out;
    }

    public function close(int $year, string $period): RedirectResponse
    {
        return $this->attempt(fn () => $this->vat->close($year, $period), 'Liquidazione chiusa.');
    }

    public function reopen(int $year, string $period): RedirectResponse
    {
        return $this->attempt(fn () => $this->vat->reopen($year, $period), 'Liquidazione riaperta.');
    }

    public function paid(Request $request, int $year, string $period): RedirectResponse
    {
        $data = Input::of($request->validate(['paid_on' => ['nullable', 'string', 'max:10']]));
        $date = Input::optionalString($data, 'paid_on');

        return $this->attempt(fn () => $this->vat->paid($year, $period, $date), $date === null || $date === '' ? 'Versamento tolto.' : 'Versamento registrato.');
    }

    /** Un registro in CSV, per tutto l'anno o per un periodo («?periodo=»), o le liquidazioni dell'anno. */
    public function export(Request $request, int $year, string $what): HttpResponse
    {
        $rows = $this->vat->settlements($year);
        if ($what === 'liquidazioni') {
            $out = [];
            foreach ($rows as $r) {
                $s = $r['settlement'];
                if ($s === null) {
                    continue;
                }
                $out[] = [$r['period']['label'], (self::STATUS[$r['status']] ?? ''), Money::plain($r['totals']['sales']), Money::plain($r['totals']['fees']), Money::plain($r['totals']['purchases']),
                    Money::plain($s['carried_in']), Money::plain($s['interest']), Money::plain($s['payable']), Money::plain($s['carried_out']), self::d($r['period']['due']), $r['paid_on'] === null ? '' : self::d($r['paid_on'])];
            }
            $csv = Csv::build(['Periodo', 'Stato', 'IVA vendite', 'IVA corrispettivi', 'IVA acquisti', 'Dal periodo prima (credito +, debito −)', 'Interessi (solo liquidazioni chiuse prima del 3/12/2026)', 'Saldo a debito (indicativo)', 'Al periodo dopo', 'Scadenza', 'Versata il'], $out);

            return self::csv($csv, 'liquidazioni-iva-'.$year.'.csv');
        }
        $from = $year.'-01-01';
        $to = $year.'-12-31';
        $name = $what.'-'.$year;
        foreach ($rows as $r) {
            if ($r['period']['key'] === $request->query('periodo')) {
                [$from, $to, $name] = [$r['period']['from'], $r['period']['to'], $what.'-'.$r['period']['key']];
            }
        }
        $key = self::EXPORTS[$what] ?? 'sales';
        $lines = $this->vat->registers($from, $to)[$key];
        $purchases = $key === 'purchases';
        $out = array_map(static fn (array $l): array => [self::d($l['date']), $l['ref'], $l['description'], self::rate($l['rate']), Money::plain($l['taxable']), Money::plain($l['vat']),
            ...($purchases ? [Money::plain($l['deductible'])] : []), Money::plain($l['total'])], $lines);
        $head = ['Data', 'Documento', 'Descrizione', 'Aliquota', 'Imponibile', 'IVA', ...($purchases ? ['IVA detraibile'] : []), 'Totale'];

        return self::csv(Csv::build($head, $out), 'registro-iva-'.$name.'.csv');
    }

    /**
     * @param  Row  $r
     * @return array<string, mixed>
     */
    private function row(array $r): array
    {
        $s = $r['settlement'];

        return [
            'key' => $r['period']['key'], 'label' => $r['period']['label'], 'due' => self::d($r['period']['due']), 'status' => $r['status'], 'status_label' => (self::STATUS[$r['status']] ?? ''),
            'sales' => Money::format($r['totals']['sales']), 'fees' => Money::format($r['totals']['fees']), 'purchases' => Money::format($r['totals']['purchases']),
            'carried_in' => $s === null ? null : Money::format($s['carried_in']), 'interest' => $s === null ? null : Money::format($s['interest']),
            'payable' => $s === null ? null : Money::format($s['payable']), 'payable_cents' => $s['payable'] ?? 0,
            'carried_out' => $s === null ? null : Money::format(abs($s['carried_out'])), 'carried_debt' => ($s['carried_out'] ?? 0) < 0,
            'paid_on' => $r['paid_on'] === null ? null : self::d($r['paid_on']), 'paid_on_iso' => $r['paid_on'], 'changed' => $r['changed'],
        ];
    }

    private static function rate(?int $rate): string
    {
        return $rate === null ? '—' : ($rate === 0 ? 'esente' : $rate.'%');
    }

    private static function csv(string $csv, string $name): HttpResponse
    {
        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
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
