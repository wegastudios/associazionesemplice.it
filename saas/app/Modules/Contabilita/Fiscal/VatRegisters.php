<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Rules\VatRules;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgFiscal;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Registri IVA e liquidazione periodica (add-on Fiscale, funzione «vat_registers»). DA FAR CONTROLLARE AI CONSULENTI
 * prima di accenderla: le fonti di legge stanno in {@see VatRules}.
 *
 * I tre registri si leggono dalla prima nota, per data del movimento, senza tabelle proprie:
 * - vendite (DPR 633/72 art. 23; dal 1/1/2027 TU IVA art. 86, DA FAR CONTROLLARE come i seguenti): gli incassi delle fatture registrate dalla Fatturazione (riferimento «FE n. …») e le
 *   loro note di credito (storni con lo stesso riferimento);
 * - corrispettivi (art. 24; TU art. 87):gli altri incassi con l'aliquota, sommati per giorno e aliquota, meno i loro storni;
 * - acquisti (art. 25; TU art. 88): le spese con l'aliquota. Le spese dell'attività istituzionale si registrano senza
 *   aliquota (art. 19-ter; TU art. 60); quelle in uso promiscuo hanno la percentuale detraibile, e l'anno può avere il pro-rata (vedi
 *   {@see VatRules::deductible}): in liquidazione conta l'IVA detraibile. Il reverse charge si elenca a parte: la prima
 *   nota non ha la sua IVA.
 * Uno storno senza aliquota prende quella dell'incasso che restituisce.
 *
 * Nessun invio all'Agenzia: stampa e CSV per il commercialista. La liquidazione chiusa si salva com'era.
 *
 * @phpstan-import-type Period from VatRules
 * @phpstan-import-type Settlement from VatRules
 *
 * @phpstan-type Line array{id: string, date: string, ref: string, description: string, rate: int|null, taxable: int, vat: int, deductible: int, total: int, credit_note: bool}
 * @phpstan-type Registers array{sales: list<Line>, fees: list<Line>, purchases: list<Line>, reverse_charge: list<Line>}
 * @phpstan-type Totals array{sales: int, fees: int, purchases: int}
 * @phpstan-type Row array{period: Period, status: string, totals: Totals, settlement: Settlement|null, paid_on: string|null, changed: bool, closed_at: string|null}
 */
final readonly class VatRegisters
{
    public const FE_PREFIX = 'FE n.';

    public const CLOSED = 'closed';

    public const TO_CLOSE = 'to_close';

    public const RUNNING = 'running';

    public const FUTURE = 'future';

    /** Periodo finito prima del primo movimento con l'IVA: niente da chiudere né da ricordare (come il plugin). */
    public const UNUSED = 'unused';

    /** Giorni di anticipo del promemoria L.398 (quello IVA è una regola fiscale, ContabilitaFiscalRules). */
    public const WARN_DAYS = 10;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private Auth $auth,
        private AddOns $features,
        private OrgFiscal $fiscal,
        private FiscalRules $rules,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::VatRegisters);
    }

    public function hasVat(): bool
    {
        return $this->fiscal->hasVat();
    }

    /**
     * I movimenti dei registri nel periodo.
     *
     * @return Registers
     */
    public function registers(string $from, string $to): array
    {
        $out = ['sales' => [], 'fees' => [], 'purchases' => [], 'reverse_charge' => []];
        $fees = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT t.id, t.tx_date, t.type, t.reversal, t.amount_cents, t.vat_cents, t.vat_rate, o.vat_rate AS original_rate,
                   t.vat_reverse_charge, t.vat_deductible_bp, y.prorata_bp, coalesce(t.document_ref, '') AS ref, t.description, c.name AS category
            FROM app.transactions t
            JOIN app.categories c ON c.org_id = t.org_id AND c.id = t.category_id
            LEFT JOIN app.transactions o ON t.reversal AND o.org_id = t.org_id AND o.id = t.refund_of
            LEFT JOIN app.vat_years y ON y.org_id = t.org_id AND y.year = extract(year FROM t.tx_date)::int
            WHERE t.voided_at IS NULL AND t.type IN ('income', 'expense') AND t.tx_date BETWEEN ?::date AND ?::date
              AND (t.vat_rate IS NOT NULL OR t.vat_reverse_charge OR (t.reversal AND o.vat_rate IS NOT NULL))
            ORDER BY t.tx_date, t.created_at, t.id
        SQL, [$from, $to]) as $r) {
            if (! is_object($r)) {
                continue;
            }
            $s = static fn (string $k): string => is_scalar($r->{$k} ?? null) ? (string) $r->{$k} : '';
            $n = static fn (string $k): ?int => is_numeric($r->{$k} ?? null) ? (int) $r->{$k} : null;
            $gross = $n('amount_cents') ?? 0;
            $ownRate = $n('vat_rate');
            $rate = $ownRate ?? $n('original_rate');
            $split = $ownRate !== null ? ['taxable' => $gross - ($n('vat_cents') ?? 0), 'vat' => $n('vat_cents') ?? 0] : VatRules::split($gross, $rate);
            $reversal = (bool) ($r->reversal ?? false);
            $ref = $s('ref');
            $desc = trim($s('description'));
            $deductible = $s('type') === 'expense' && ! $reversal ? VatRules::deductible($split['vat'], $n('vat_deductible_bp'), $n('prorata_bp')) : $split['vat'];
            $line = ['id' => $s('id'), 'date' => substr($s('tx_date'), 0, 10), 'ref' => $ref, 'description' => $desc === '' ? $s('category') : $desc,
                'rate' => $rate, 'taxable' => $split['taxable'], 'vat' => $split['vat'], 'deductible' => $deductible, 'total' => $gross, 'credit_note' => $reversal];
            if ($reversal) {
                $line = ['taxable' => -$line['taxable'], 'vat' => -$line['vat'], 'deductible' => -$line['deductible'], 'total' => -$line['total']] + $line;
            }
            if ($s('type') === 'income' || $reversal) {
                if (str_starts_with($ref, self::FE_PREFIX)) {
                    $out['sales'][] = $line;
                } else {
                    $key = $line['date'].'|'.($rate ?? '');
                    $fees[$key] ??= ['id' => $key, 'date' => $line['date'], 'ref' => '', 'description' => 'Corrispettivi del giorno', 'rate' => $rate, 'taxable' => 0, 'vat' => 0, 'deductible' => 0, 'total' => 0, 'credit_note' => false];
                    $fees[$key]['taxable'] += $line['taxable'];
                    $fees[$key]['vat'] += $line['vat'];
                    $fees[$key]['deductible'] += $line['deductible'];
                    $fees[$key]['total'] += $line['total'];
                }
            } elseif ((bool) ($r->vat_reverse_charge ?? false)) {
                $out['reverse_charge'][] = ['rate' => null, 'taxable' => $gross, 'vat' => 0, 'deductible' => 0] + $line;
            } else {
                $out['purchases'][] = $line;
            }
        }
        $out['fees'] = array_values($fees);

        return $out;
    }

    /**
     * Riepilogo per aliquota di un registro.
     *
     * @param  list<Line>  $lines
     * @return list<array{rate: int|null, taxable: int, vat: int, deductible: int, total: int}>
     */
    public static function byRate(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $k = $l['rate'] ?? -1;
            $out[$k] ??= ['rate' => $l['rate'], 'taxable' => 0, 'vat' => 0, 'deductible' => 0, 'total' => 0];
            $out[$k]['taxable'] += $l['taxable'];
            $out[$k]['vat'] += $l['vat'];
            $out[$k]['deductible'] += $l['deductible'];
            $out[$k]['total'] += $l['total'];
        }
        krsort($out);

        return array_values($out);
    }

    /**
     * IVA dei tre registri.
     *
     * @param  Registers  $r
     * @return Totals
     */
    public static function totals(array $r): array
    {
        $out = ['sales' => 0, 'fees' => 0, 'purchases' => 0];
        foreach (array_keys($out) as $k) {
            foreach ($r[$k] as $l) {
                // Degli acquisti conta la parte detraibile (spesa promiscua e pro-rata dell'anno).
                $out[$k] += $k === 'purchases' ? $l['deductible'] : $l['vat'];
            }
        }

        return $out;
    }

    /**
     * Periodicità e credito di partenza dell'anno. Senza impostazione: mensile, e il credito (o il debito rinviato) che
     * l'ultima liquidazione chiusa dell'anno prima passa a questo. Il pro-rata vuoto vuol dire nessun pro-rata.
     *
     * @return array{regime: string, opening: int, prorata: int|null, saved: bool}
     */
    public function year(int $year): array
    {
        $r = $this->connection()->table('app.vat_years')->where('year', $year)->first();
        if (is_object($r)) {
            $regime = is_string($r->regime ?? null) && VatRules::isRegime($r->regime) ? $r->regime : VatRules::MONTHLY;

            return ['regime' => $regime, 'opening' => is_numeric($r->opening_credit_cents ?? null) ? (int) $r->opening_credit_cents : 0,
                'prorata' => is_numeric($r->prorata_bp ?? null) ? (int) $r->prorata_bp : null, 'saved' => true];
        }
        $prev = $this->connection()->table('app.vat_settlements')->where('year', $year - 1)->orderByDesc('period_to')->value('carried_out');

        return ['regime' => VatRules::MONTHLY, 'opening' => is_numeric($prev) ? (int) $prev : 0, 'prorata' => null, 'saved' => false];
    }

    /**
     * Il pro-rata dell'anno (art. 19 c. 5 e 19-bis DPR 633/72), scritto come lo dà il commercialista; vuoto = nessuno.
     * Si può cambiare anche con liquidazioni chiuse: quelle restano com'erano e si segnalano come cambiate, perché la
     * percentuale definitiva si conosce a fine anno e la rettifica la fa il commercialista. DA FAR CONTROLLARE AI CONSULENTI.
     *
     * @throws LedgerError
     */
    public function saveProrata(int $year, ?int $bp): void
    {
        if ($bp !== null && ($bp < 0 || $bp > 10000)) {
            throw new LedgerError('Il pro-rata deve stare tra 0% e 100%.');
        }
        $y = $this->year($year);
        $this->connection()->table('app.vat_years')->upsert(
            [['org_id' => $this->context->require()->id, 'year' => $year, 'regime' => $y['regime'], 'opening_credit_cents' => max(0, $y['opening']), 'prorata_bp' => $bp, 'updated_at' => now()]],
            ['org_id', 'year'], ['prorata_bp', 'updated_at'],
        );
        $this->audit->record('vat.prorata_saved', 'app.vat_years', null, ['year' => $year, 'bp' => $bp]);
    }

    /**
     * Le liquidazioni dell'anno, periodo per periodo: chiuse (con i numeri salvati), da chiudere, in corso, future.
     *
     * @return list<Row>
     */
    public function settlements(int $year, ?string $today = null): array
    {
        $today ??= $this->today();
        $y = $this->year($year);
        $closed = [];
        foreach ($this->connection()->table('app.vat_settlements')->where('year', $year)->get() as $c) {
            if (is_object($c) && is_string($c->period ?? null)) {
                $closed[$c->period] = $c;
            }
        }
        $periods = VatRules::periods($year, $y['regime']);
        $all = $this->registers($year.'-01-01', $year.'-12-31');
        // L'anno comincia dal primo movimento con l'IVA o, se viene prima, dalla prima liquidazione chiusa; con un credito di
        // partenza da gennaio. Così, chiuso il primo periodo, quelli prima non tornano da chiudere.
        $starts = [$this->firstDay()];
        foreach ($periods as $p) {
            $starts[] = isset($closed[$p['key']]) ? $p['from'] : null;
        }
        $starts = array_filter($starts, static fn (?string $d): bool => $d !== null);
        $first = $y['opening'] !== 0 ? $year.'-01-01' : ($starts === [] ? null : min($starts));
        $carry = $y['opening'];
        $out = [];
        foreach ($periods as $p) {
            $totals = self::totals(self::slice($all, $p['from'], $p['to']));
            $c = $closed[$p['key']] ?? null;
            if ($c !== null) {
                $num = static fn (string $k): int => is_numeric($c->{$k} ?? null) ? (int) $c->{$k} : 0;
                $stored = ['sales' => $num('sales_vat'), 'fees' => $num('fees_vat'), 'purchases' => $num('purchases_vat')];
                $s = ['debit' => $stored['sales'] + $stored['fees'], 'credit' => $stored['purchases'], 'carried_in' => $num('carried_in'),
                    'balance' => $stored['sales'] + $stored['fees'] - $stored['purchases'] - $num('carried_in'), 'interest' => $num('interest'), 'payable' => $num('payable'), 'carried_out' => $num('carried_out')];
                $carry = $s['carried_out'];
                $out[] = ['period' => $p, 'status' => self::CLOSED, 'totals' => $stored, 'settlement' => $s,
                    'paid_on' => is_string($c->paid_on ?? null) ? substr($c->paid_on, 0, 10) : null, 'changed' => $stored !== $totals,
                    'closed_at' => is_string($c->created_at ?? null) ? substr($c->created_at, 0, 10) : null];

                continue;
            }
            if ($p['from'] > $today) {
                $out[] = ['period' => $p, 'status' => self::FUTURE, 'totals' => $totals, 'settlement' => null, 'paid_on' => null, 'changed' => false, 'closed_at' => null];

                continue;
            }
            if ($p['to'] < $today && ($first === null || $p['to'] < $first)) {
                $out[] = ['period' => $p, 'status' => self::UNUSED, 'totals' => $totals, 'settlement' => null, 'paid_on' => null, 'changed' => false, 'closed_at' => null];

                continue;
            }
            $s = VatRules::settle($totals['sales'] + $totals['fees'], $totals['purchases'], $carry, $y['regime']);
            $carry = $s['carried_out'];
            $out[] = ['period' => $p, 'status' => $p['to'] < $today ? self::TO_CLOSE : self::RUNNING, 'totals' => $totals, 'settlement' => $s, 'paid_on' => null, 'changed' => false, 'closed_at' => null];
        }

        return $out;
    }

    /**
     * Le righe dei registri tra due date (dentro l'anno già letto).
     *
     * @param  Registers  $r
     * @return Registers
     */
    public static function slice(array $r, string $from, string $to): array
    {
        $in = static fn (array $l): bool => $l['date'] >= $from && $l['date'] <= $to;

        return ['sales' => array_values(array_filter($r['sales'], $in)), 'fees' => array_values(array_filter($r['fees'], $in)),
            'purchases' => array_values(array_filter($r['purchases'], $in)), 'reverse_charge' => array_values(array_filter($r['reverse_charge'], $in))];
    }

    /** Periodicità e credito di partenza: si cambiano solo finché l'anno non ha liquidazioni chiuse. @throws LedgerError */
    public function saveYear(int $year, string $regime, int $openingCents): void
    {
        if (! VatRules::isRegime($regime)) {
            throw new LedgerError('Scegli la periodicità: mensile o trimestrale.');
        }
        if ($openingCents < 0 || $openingCents > 100_000_000_000) {
            throw new LedgerError('Credito di partenza non valido.');
        }
        $now = $this->year($year);
        if (($now['regime'] !== $regime || $now['opening'] !== $openingCents) && $this->connection()->table('app.vat_settlements')->where('year', $year)->exists()) {
            throw new LedgerError('L\'anno '.$year.' ha già liquidazioni chiuse: per cambiare periodicità o credito di partenza riaprile prima, dall\'ultima.');
        }
        $this->connection()->table('app.vat_years')->upsert(
            [['org_id' => $this->context->require()->id, 'year' => $year, 'regime' => $regime, 'opening_credit_cents' => $openingCents, 'updated_at' => now()]],
            ['org_id', 'year'], ['regime', 'opening_credit_cents', 'updated_at'],
        );
        $this->audit->record('vat.year_saved', 'app.vat_years', null, ['year' => $year, 'regime' => $regime, 'opening' => $openingCents]);
    }

    /** Chiude la liquidazione: solo la prima ancora aperta, e solo a periodo finito. I numeri restano com'erano. @throws LedgerError */
    public function close(int $year, string $period, ?string $today = null): void
    {
        $today ??= $this->today();
        $c = $this->connection();
        $c->transaction(function () use ($c, $year, $period, $today): void {
            if (! VatRules::validPeriod($period, $year, $this->year($year)['regime'])) {
                throw new LedgerError('Periodo non valido per la periodicità dell\'anno.');
            }
            if ($c->table('app.vat_settlements')->where('year', $year)->where('period', $period)->exists()) {
                throw new LedgerError('Questa liquidazione è già chiusa.');
            }
            if ($this->hasEarlierOpen($year - 1, $today)) {
                throw new LedgerError('Chiudi prima le liquidazioni dell\'anno '.($year - 1).'.');
            }
            $y = $this->year($year);
            $row = null;
            foreach ($this->settlements($year, $today) as $r) {
                if ($r['status'] === self::CLOSED) {
                    continue;
                }
                if ($r['status'] === self::UNUSED) {
                    if ($r['period']['key'] === $period) {
                        throw new LedgerError('In questo periodo non ci sono ancora movimenti con IVA: non c\'è niente da chiudere.');
                    }

                    continue;
                }
                if ($r['period']['key'] !== $period) {
                    throw new LedgerError('Chiudi prima la liquidazione di '.mb_strtolower($r['period']['label']).'.');
                }
                $row = $r;
                break;
            }
            if ($row === null || $row['settlement'] === null || $row['status'] !== self::TO_CLOSE) {
                throw new LedgerError($row === null ? 'Questa liquidazione è già chiusa.' : 'Il periodo non è ancora finito.');
            }
            if (! $y['saved']) {
                $c->table('app.vat_years')->insert(['org_id' => $this->context->require()->id, 'year' => $year, 'regime' => $y['regime'], 'opening_credit_cents' => max(0, $y['opening'])]);
            }
            $s = $row['settlement'];
            $id = (string) Str::uuid();
            $c->table('app.vat_settlements')->insert([
                'org_id' => $this->context->require()->id, 'id' => $id, 'year' => $year, 'period' => $period, 'regime' => $y['regime'],
                'period_from' => $row['period']['from'], 'period_to' => $row['period']['to'],
                'sales_vat' => $row['totals']['sales'], 'fees_vat' => $row['totals']['fees'], 'purchases_vat' => $row['totals']['purchases'],
                'carried_in' => $s['carried_in'], 'interest' => $s['interest'], 'payable' => $s['payable'], 'carried_out' => $s['carried_out'],
                'due_on' => $row['period']['due'], 'closed_by' => $this->userId(),
            ]);
            $this->audit->record('vat.closed', 'app.vat_settlements', $id, ['period' => $period, 'payable' => $s['payable']]);
        });
    }

    /** Il giorno del primo movimento con l'IVA (aliquota o reverse charge), o null. */
    private function firstDay(): ?string
    {
        $day = $this->connection()->table('app.transactions')->whereNull('voided_at')->whereIn('type', ['income', 'expense'])
            ->where(static fn (Builder $q) => $q->whereNotNull('vat_rate')->orWhere('vat_reverse_charge', true))->min('tx_date');

        return is_string($day) ? substr($day, 0, 10) : null;
    }

    /** Un anno già impostato (o con liquidazioni chiuse) che ha ancora periodi finiti da chiudere? Un anno mai usato qui, no. */
    private function hasEarlierOpen(int $year, string $today): bool
    {
        if (! $this->connection()->table('app.vat_years')->where('year', $year)->exists()) {
            return false;
        }
        foreach ($this->settlements($year, $today) as $r) {
            if ($r['status'] === self::TO_CLOSE) {
                return true;
            }
        }

        return false;
    }

    /** Riapre l'ultima liquidazione chiusa (e solo quella, se non ce ne sono di anni dopo). @throws LedgerError */
    public function reopen(int $year, string $period): void
    {
        $c = $this->connection();
        $last = $c->table('app.vat_settlements')->orderByDesc('period_to')->first();
        if (! is_object($last) || ($last->period ?? null) !== $period || (int) (is_numeric($last->year ?? null) ? $last->year : 0) !== $year) {
            throw new LedgerError('Si riapre solo l\'ultima liquidazione chiusa.');
        }
        $id = is_string($last->id ?? null) ? $last->id : '';
        $c->table('app.vat_settlements')->where('id', $id)->delete();
        $this->audit->record('vat.reopened', 'app.vat_settlements', $id, ['period' => $period]);
    }

    /**
     * Gli anni da mostrare: quelli con liquidazioni o impostazioni, quelli con movimenti IVA, e l'anno di oggi.
     *
     * @return list<int>
     */
    public function years(): array
    {
        $c = $this->connection();
        $years = [(int) substr($this->today(), 0, 4)];
        foreach ($c->table('app.vat_years')->pluck('year') as $y) {
            $years[] = is_numeric($y) ? (int) $y : 0;
        }
        foreach ($c->select('SELECT DISTINCT extract(year FROM tx_date)::int AS y FROM app.transactions WHERE voided_at IS NULL AND (vat_rate IS NOT NULL OR vat_reverse_charge)') as $r) {
            $years[] = is_object($r) && is_numeric($r->y ?? null) ? (int) $r->y : 0;
        }
        $years = array_values(array_unique(array_filter($years, static fn (int $y): bool => $y >= 2000)));
        rsort($years);

        return $years;
    }

    /**
     * Promemoria delle scadenze (titolare 9/12/2026): periodi finiti ancora da chiudere e passare al commercialista, vicini o
     * passati. Il versamento lo segue il commercialista: il gestionale non lo registra. Si spengono e si anticipano dalle
     * regole fiscali (iva.promemoria, iva.promemoria_giorni).
     *
     * @return list<array{label: string, due: string, past: bool}>
     */
    public function alerts(?string $today = null): array
    {
        $today ??= $this->today();
        if (! $this->enabled() || ! $this->rules->bool(ContabilitaFiscalRules::VAT_REMINDERS, $today) || ! $this->hasVat()) {
            return [];
        }
        $warn = (new DateTimeImmutable($today))->modify('+'.$this->rules->int(ContabilitaFiscalRules::VAT_REMINDER_DAYS, $today).' days')->format('Y-m-d');
        $out = [];
        $year = (int) substr($today, 0, 4);
        foreach ([$year - 1, $year] as $y) {
            // L'anno prima solo se è stato usato qui: senza, ogni mese passato sarebbe un promemoria.
            if ($y < $year && ! $this->connection()->table('app.vat_years')->where('year', $y)->exists()) {
                continue;
            }
            foreach ($this->settlements($y, $today) as $r) {
                $due = $r['period']['due'];
                if ($r['status'] === self::TO_CLOSE && $due <= $warn) {
                    $out[] = ['label' => $r['period']['label'], 'due' => $due, 'past' => $due < $today];
                }
            }
        }

        return $out;
    }

    public function count(): int
    {
        return $this->connection()->table('app.vat_settlements')->count() + $this->connection()->table('app.vat_years')->count();
    }

    /** I dati dell'add-on, per il ritiro: liquidazioni e impostazioni degli anni. La prima nota non si tocca. */
    public function purge(): int
    {
        $c = $this->connection();

        return $c->table('app.vat_settlements')->delete() + $c->table('app.vat_years')->delete();
    }

    /**
     * Tutte le liquidazioni chiuse, per l'esportazione.
     *
     * @return list<array<string, string|int|null>>
     */
    public function allClosed(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.vat_settlements')->orderBy('period_from')->get() as $r) {
            if (! is_object($r)) {
                continue;
            }
            $row = [];
            foreach (['year', 'period', 'regime', 'period_from', 'period_to', 'sales_vat', 'fees_vat', 'purchases_vat', 'carried_in', 'interest', 'payable', 'carried_out', 'due_on', 'paid_on'] as $k) {
                $v = $r->{$k} ?? null;
                $row[$k] = is_int($v) || is_string($v) ? $v : (is_numeric($v) ? (int) $v : null);
            }
            $out[] = $row;
        }

        return $out;
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
