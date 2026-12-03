<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Rules\L398Rules;
use App\Modules\Contabilita\Rules\VatRules;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgFiscal;
use App\Modules\Core\Contracts\OrgSettings;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Regime della L. 398/1991 (add-on Fiscale, funzione «l398»). DA FAR CONTROLLARE AI CONSULENTI prima di accenderla:
 * le fonti di legge stanno in {@see L398Rules}.
 *
 * Vale solo per un ente sportivo (forma dell'ente «ASD») con la partita IVA, dalla data dell'opzione. I proventi
 * commerciali sono gli incassi (meno gli storni) delle voci d'entrata a cui l'associazione dà un tipo di provento 398;
 * si contano al netto dell'IVA. Il prospetto mensile (D.M. 11/2/1997) mostra l'IVA dei proventi, la detrazione
 * forfettaria per tipo e l'IVA dovuta; il versamento è trimestrale. Il contatore dei 400.000 € avvisa soltanto: la
 * decadenza la valuta il commercialista.
 *
 * @phpstan-import-type Quarter from L398Rules
 *
 * @phpstan-type KindSums array{taxable: int, vat: int, deduction: int}
 * @phpstan-type Month array{month: string, label: string, in_regime: bool, kinds: array<string, KindSums>, taxable: int, vat: int, deduction: int, due: int, cumulative: int}
 * @phpstan-type QuarterRow array{quarter: int, from: string, to: string, due: string, amount: int, paid_on: string|null, ended: bool}
 * @phpstan-type Year array{year: int, months: list<Month>, quarters: list<QuarterRow>, proceeds: int, counter: string, crossed: string|null, ends_from: string|null, previous: int, previous_counter: string, capital_gains: int, income: int}
 */
final readonly class L398Service
{
    public const SINCE_KEY = 'fiscale.l398_since';

    private const MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private AddOns $features,
        private OrgFiscal $fiscal,
        private OrgSettings $settings,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::L398);
    }

    /** Ente sportivo (forma «ASD» nei dati dell'ente) con la partita IVA. */
    public function eligible(): bool
    {
        return $this->settings->get('ente.kind') === 'asd' && $this->fiscal->hasVat();
    }

    /** La data dell'opzione, o null se l'associazione non è in 398. */
    public function since(): ?string
    {
        $v = $this->settings->get(self::SINCE_KEY);

        return is_string($v) && self::date($v) !== null ? $v : null;
    }

    /** Opzione per il regime (data) o uscita (null). @throws LedgerError */
    public function saveOption(?string $since): void
    {
        if ($since !== null && $since !== '') {
            if (! $this->eligible()) {
                throw new LedgerError('La L. 398 vale solo per le associazioni sportive dilettantistiche con la partita IVA: controlla la forma e la partita IVA nei dati dell\'ente.');
            }
            $since = self::date($since) ?? throw new LedgerError('Indica la data dell\'opzione.');
        } else {
            $since = null;
        }
        $this->settings->set(self::SINCE_KEY, $since);
        $this->audit->record($since === null ? 'fiscal_regime.option_removed' : 'fiscal_regime.option_saved', 'fiscal_regime', null, ['since' => $since]);
    }

    /**
     * Le voci d'entrata attive, con il tipo di provento 398 se ce l'hanno.
     *
     * @return list<array{id: string, name: string, kind: string|null}>
     */
    public function categories(): array
    {
        $out = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT c.id, c.name, l.kind FROM app.categories c
            LEFT JOIN app.l398_categories l ON l.org_id = c.org_id AND l.category_id = c.id
            WHERE c.deleted_at IS NULL AND c.kind = ANY (?::text[])
            ORDER BY c.sort_order, c.name
        SQL, ['{'.implode(',', self::incomeKinds()).'}']) as $r) {
            if (is_object($r) && is_string($r->id ?? null) && is_string($r->name ?? null)) {
                $out[] = ['id' => $r->id, 'name' => $r->name, 'kind' => is_string($r->kind ?? null) ? $r->kind : null];
            }
        }

        return $out;
    }

    /**
     * Il tipo di provento delle voci d'entrata: null o '' toglie la voce dai proventi commerciali.
     *
     * @param  array<string, string|null>  $kinds  id della voce => tipo
     *
     * @throws LedgerError
     */
    public function saveCategories(array $kinds): void
    {
        $known = array_column($this->categories(), 'id');
        $c = $this->connection();
        $c->transaction(function () use ($c, $kinds, $known): void {
            foreach ($kinds as $id => $kind) {
                if (! in_array($id, $known, true)) {
                    throw new LedgerError('Voce d\'entrata non trovata.');
                }
                if ($kind === null || $kind === '') {
                    $c->table('app.l398_categories')->where('category_id', $id)->delete();

                    continue;
                }
                if (! L398Rules::isKind($kind)) {
                    throw new LedgerError('Tipo di provento non valido.');
                }
                $c->table('app.l398_categories')->upsert([['org_id' => $this->context->require()->id, 'category_id' => $id, 'kind' => $kind, 'updated_at' => now()]],
                    ['org_id', 'category_id'], ['kind', 'updated_at']);
            }
        });
        $this->audit->record('fiscal_regime.categories_saved', 'fiscal_regime', null, ['count' => count($kinds)]);
    }

    /**
     * Il prospetto dell'anno solare: mesi, trimestri con il versamento, contatore dei 400.000 €, stima del reddito.
     *
     * @return Year
     */
    public function year(int $year, ?string $today = null): array
    {
        $today ??= $this->today();
        $since = $this->since();
        $startMonth = $since === null ? null : substr($since, 0, 7);
        $byMonth = $this->proceeds($year.'-01-01', $year.'-12-31');
        $months = [];
        $cumulative = 0;
        $crossed = null;
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $kinds = $byMonth[$key] ?? [];
            $row = ['taxable' => 0, 'vat' => 0, 'deduction' => 0];
            foreach ($kinds as $sums) {
                $row['taxable'] += $sums['taxable'];
                $row['vat'] += $sums['vat'];
                $row['deduction'] += $sums['deduction'];
            }
            $cumulative += $row['taxable'];
            if ($crossed === null && $cumulative > L398Rules::CAP) {
                $crossed = $key;
            }
            $inRegime = $startMonth !== null && $key >= $startMonth;
            $months[] = ['month' => $key, 'label' => ucfirst(self::MONTHS[$m - 1]).' '.$year, 'in_regime' => $inRegime, 'kinds' => $kinds] + $row
                + ['due' => $inRegime ? $row['vat'] - $row['deduction'] : 0, 'cumulative' => $cumulative];
        }
        $y = $this->connection()->table('app.l398_years')->where('year', $year)->first();
        $quarters = [];
        foreach (L398Rules::quarters($year) as $q) {
            $amount = 0;
            foreach ($months as $mo) {
                if ($mo['month'] >= substr($q['from'], 0, 7) && $mo['month'] <= substr($q['to'], 0, 7)) {
                    $amount += $mo['due'];
                }
            }
            $paid = is_object($y) ? ($y->{'q'.$q['quarter'].'_paid_on'} ?? null) : null;
            $quarters[] = $q + ['amount' => max(0, $amount), 'paid_on' => is_string($paid) ? substr($paid, 0, 10) : null, 'ended' => $q['to'] < $today];
        }
        $gains = is_object($y) && is_numeric($y->capital_gains_cents ?? null) ? (int) $y->capital_gains_cents : 0;
        $previous = 0;
        foreach ($this->proceeds(($year - 1).'-01-01', ($year - 1).'-12-31') as $kinds) {
            foreach ($kinds as $sums) {
                $previous += $sums['taxable'];
            }
        }

        return ['year' => $year, 'months' => $months, 'quarters' => $quarters, 'proceeds' => $cumulative, 'counter' => L398Rules::counter($cumulative),
            'crossed' => $crossed, 'ends_from' => $crossed === null ? null : L398Rules::endsFrom($crossed),
            'previous' => $previous, 'previous_counter' => L398Rules::counter($previous), 'capital_gains' => $gains, 'income' => L398Rules::income($cumulative, $gains)];
    }

    /**
     * Proventi commerciali per mese e tipo, al netto dell'IVA. Lo storno senza aliquota prende quella del suo incasso.
     *
     * @return array<string, array<string, KindSums>>
     */
    public function proceeds(string $from, string $to): array
    {
        $out = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT to_char(t.tx_date, 'YYYY-MM') AS month, l.kind, t.reversal, t.amount_cents, t.vat_cents, t.vat_rate, o.vat_rate AS original_rate
            FROM app.transactions t
            JOIN app.l398_categories l ON l.org_id = t.org_id AND l.category_id = t.category_id
            LEFT JOIN app.transactions o ON t.reversal AND o.org_id = t.org_id AND o.id = t.refund_of
            WHERE t.voided_at IS NULL AND (t.type = 'income' OR t.reversal) AND t.tx_date BETWEEN ?::date AND ?::date
        SQL, [$from, $to]) as $r) {
            if (! is_object($r) || ! is_string($r->month ?? null) || ! is_string($r->kind ?? null)) {
                continue;
            }
            $n = static fn (string $k): ?int => is_numeric($r->{$k} ?? null) ? (int) $r->{$k} : null;
            $gross = $n('amount_cents') ?? 0;
            $own = $n('vat_rate');
            $split = $own !== null ? ['taxable' => $gross - ($n('vat_cents') ?? 0), 'vat' => $n('vat_cents') ?? 0] : VatRules::split($gross, $n('original_rate'));
            $sign = (bool) ($r->reversal ?? false) ? -1 : 1;
            $out[$r->month][$r->kind] ??= ['taxable' => 0, 'vat' => 0, 'deduction' => 0];
            $out[$r->month][$r->kind]['taxable'] += $sign * $split['taxable'];
            $out[$r->month][$r->kind]['vat'] += $sign * $split['vat'];
        }
        $result = [];
        foreach ($out as $month => $kinds) {
            foreach ($kinds as $kind => $sums) {
                $result[$month][$kind] = ['taxable' => $sums['taxable'], 'vat' => $sums['vat'], 'deduction' => L398Rules::deduction($sums['vat'], $kind)];
            }
        }

        return $result;
    }

    /** Plusvalenze dell'anno, per la stima del reddito. @throws LedgerError */
    public function saveGains(int $year, int $cents): void
    {
        if ($cents < 0 || $cents > 100_000_000_000) {
            throw new LedgerError('Importo delle plusvalenze non valido.');
        }
        $this->connection()->table('app.l398_years')->upsert([['org_id' => $this->context->require()->id, 'year' => $year, 'capital_gains_cents' => $cents, 'updated_at' => now()]],
            ['org_id', 'year'], ['capital_gains_cents', 'updated_at']);
        $this->audit->record('fiscal_regime.gains_saved', 'fiscal_regime', null, ['year' => $year, 'cents' => $cents]);
    }

    /** Segna (o toglie) il versamento di un trimestre finito. @throws LedgerError */
    public function paid(int $year, int $quarter, ?string $date): void
    {
        if ($quarter < 1 || $quarter > 4) {
            throw new LedgerError('Trimestre non valido.');
        }
        $d = null;
        if ($date !== null && $date !== '') {
            $d = self::date($date) ?? throw new LedgerError('Indica la data del versamento.');
            if ($d > $this->today()) {
                throw new LedgerError('La data del versamento non può essere futura.');
            }
        }
        $col = 'q'.$quarter.'_paid_on';
        $this->connection()->table('app.l398_years')->upsert([['org_id' => $this->context->require()->id, 'year' => $year, $col => $d, 'updated_at' => now()]],
            ['org_id', 'year'], [$col, 'updated_at']);
        $this->audit->record($d === null ? 'fiscal_regime.unpaid' : 'fiscal_regime.paid', 'fiscal_regime', null, ['year' => $year, 'quarter' => $quarter]);
    }

    /**
     * Avvisi per la Bacheca: contatore dei 400.000 €, limite superato l'anno prima, versamenti scaduti o vicini.
     *
     * @return list<array{kind: string, text: string, danger: bool}>
     */
    public function alerts(?string $today = null): array
    {
        $today ??= $this->today();
        if (! $this->enabled() || ! $this->eligible() || $this->since() === null) {
            return [];
        }
        $out = [];
        $year = (int) substr($today, 0, 4);
        $now = $this->year($year, $today);
        if ($now['previous_counter'] === L398Rules::OVER) {
            $out[] = ['kind' => 'previous', 'danger' => true, 'text' => 'L. 398: nel '.($year - 1).' i proventi commerciali hanno superato i 400.000 €: chiedi al commercialista se il regime vale ancora.'];
        }
        if ($now['counter'] === L398Rules::OVER) {
            $out[] = ['kind' => 'over', 'danger' => true, 'text' => 'L. 398: i proventi commerciali del '.$year.' hanno superato i 400.000 €. Il regime cessa dal mese dopo: parlane subito con il commercialista.'];
        } elseif ($now['counter'] === L398Rules::NEAR) {
            $out[] = ['kind' => 'near', 'danger' => false, 'text' => 'L. 398: i proventi commerciali del '.$year.' sono vicini al limite dei 400.000 €.'];
        }
        $warn = (new DateTimeImmutable($today))->modify('+'.VatRegisters::WARN_DAYS.' days')->format('Y-m-d');
        foreach ([$this->year($year - 1, $today), $now] as $y) {
            foreach ($y['quarters'] as $q) {
                if ($q['ended'] && $q['amount'] > 0 && $q['paid_on'] === null && $q['due'] <= $warn) {
                    $out[] = ['kind' => 'payment', 'danger' => $q['due'] < $today,
                        'text' => 'L. 398: versamento IVA del '.$q['quarter'].'º trimestre '.$y['year'].' '.($q['due'] < $today ? 'scaduto il ' : 'entro il ').date('d/m/Y', (int) strtotime($q['due'])).'.'];
                }
            }
        }

        return $out;
    }

    public function count(): int
    {
        $c = $this->connection();

        return $c->table('app.l398_categories')->count() + $c->table('app.l398_years')->count();
    }

    /** I dati dell'add-on, per il ritiro: tipi di provento, plusvalenze, versamenti e l'opzione. La prima nota resta. */
    public function purge(): int
    {
        $c = $this->connection();
        $n = $c->table('app.l398_categories')->delete() + $c->table('app.l398_years')->delete();
        $this->settings->set(self::SINCE_KEY, null);

        return $n;
    }

    /** @return list<string> */
    private static function incomeKinds(): array
    {
        return [CategoryKind::Membership->value, CategoryKind::ActivityFee->value, CategoryKind::Donation->value, CategoryKind::OtherIncome->value];
    }

    private static function date(string $v): ?string
    {
        $v = trim($v);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $dt !== false && $dt->format('Y-m-d') === $v ? $v : null;
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
