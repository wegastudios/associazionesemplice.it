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
use App\Modules\Core\Contracts\FiscalRules;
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
 * Vale per qualunque ente con la partita IVA che sceglie di applicarlo, dalla data dell'opzione: spento di partenza per
 * tutti, senza legarlo alla forma dell'ente (decisione del titolare, 3/12/2026). I proventi commerciali sono gli incassi
 * (meno gli storni) delle voci d'entrata a cui l'associazione dà un tipo di provento 398; si contano al netto dell'IVA.
 * Il prospetto mensile passa al commercialista proventi e IVA per tipo; detrazione forfettaria, IVA dovuta e reddito li
 * calcola lui. Dei versamenti trimestrali si ricorda la scadenza. Il contatore dei 400.000 € avvisa soltanto: la
 * decadenza la valuta il commercialista.
 *
 * @phpstan-import-type Quarter from L398Rules
 * @phpstan-import-type Limits from L398Rules
 *
 * @phpstan-type KindSums array{taxable: int, vat: int}
 * @phpstan-type Month array{month: string, label: string, in_regime: bool, kinds: array<string, KindSums>, taxable: int, vat: int, cumulative: int}
 * @phpstan-type QuarterRow array{quarter: int, from: string, to: string, due: string, in_regime: bool, paid_on: string|null, ended: bool}
 * @phpstan-type Year array{year: int, months: list<Month>, quarters: list<QuarterRow>, proceeds: int, counter: string, dismissed: bool, crossed: string|null, ends_from: string|null, previous: int, previous_counter: string, limits: Limits, previous_limits: Limits}
 */
final readonly class L398Service
{
    public const SINCE_KEY = 'fiscale.l398_since';

    /** Gli anni solari in cui l'ente ha chiuso l'avviso dei 300.000 € (quello dei 380.000 € non si chiude). */
    public const DISMISSED_KEY = 'fiscale.l398_warning_closed';

    private const MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private AddOns $features,
        private OrgFiscal $fiscal,
        private OrgSettings $settings,
        private FiscalRules $rules,
    ) {}

    /**
     * Limite e soglie degli avvisi scelti dall'ente per l'anno solare (vale la scelta al 31 dicembre).
     *
     * @return Limits
     */
    public function limits(int $year): array
    {
        $day = $year.'-12-31';

        return ['cap' => $this->rules->int(ContabilitaFiscalRules::L398_CAP, $day), 'warn' => $this->rules->int(ContabilitaFiscalRules::L398_WARN, $day),
            'fixed' => $this->rules->int(ContabilitaFiscalRules::L398_FIXED, $day)];
    }

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::L398);
    }

    /** Un ente con la partita IVA, di qualunque forma: se applicare il regime lo decide l'ente con il commercialista. */
    public function eligible(): bool
    {
        return $this->fiscal->hasVat();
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
                throw new LedgerError('Per la L. 398 serve la partita IVA: inseriscila nei dati dell\'ente.');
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
     * Il prospetto dell'anno solare: mesi con proventi e IVA per tipo, trimestri con la scadenza, contatore dei 400.000 €.
     *
     * @return Year
     */
    public function year(int $year, ?string $today = null): array
    {
        $today ??= $this->today();
        $since = $this->since();
        $startMonth = $since === null ? null : substr($since, 0, 7);
        $limits = $this->limits($year);
        $byMonth = $this->proceeds($year.'-01-01', $year.'-12-31');
        $months = [];
        $cumulative = 0;
        $crossed = null;
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $kinds = $byMonth[$key] ?? [];
            $row = ['taxable' => 0, 'vat' => 0];
            foreach ($kinds as $sums) {
                $row['taxable'] += $sums['taxable'];
                $row['vat'] += $sums['vat'];
            }
            $cumulative += $row['taxable'];
            if ($crossed === null && $cumulative > $limits['cap']) {
                $crossed = $key;
            }
            $inRegime = $startMonth !== null && $key >= $startMonth;
            $months[] = ['month' => $key, 'label' => ucfirst(self::MONTHS[$m - 1]).' '.$year, 'in_regime' => $inRegime, 'kinds' => $kinds] + $row
                + ['cumulative' => $cumulative];
        }
        $y = $this->connection()->table('app.l398_years')->where('year', $year)->first();
        $quarters = [];
        foreach (L398Rules::quarters($year) as $q) {
            $paid = is_object($y) ? ($y->{'q'.$q['quarter'].'_paid_on'} ?? null) : null;
            $quarters[] = $q + ['in_regime' => $startMonth !== null && substr($q['to'], 0, 7) >= $startMonth,
                'paid_on' => is_string($paid) ? substr($paid, 0, 10) : null, 'ended' => $q['to'] < $today];
        }
        $previous = 0;
        foreach ($this->proceeds(($year - 1).'-01-01', ($year - 1).'-12-31') as $kinds) {
            foreach ($kinds as $sums) {
                $previous += $sums['taxable'];
            }
        }

        $before = $this->limits($year - 1);

        return ['year' => $year, 'months' => $months, 'quarters' => $quarters, 'proceeds' => $cumulative, 'counter' => L398Rules::counter($cumulative, $limits),
            'crossed' => $crossed, 'ends_from' => $crossed === null ? null : L398Rules::endsFrom($crossed),
            'previous' => $previous, 'previous_counter' => L398Rules::counter($previous, $before), 'dismissed' => $this->dismissed($year),
            'limits' => $limits, 'previous_limits' => $before];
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
            $out[$r->month][$r->kind] ??= ['taxable' => 0, 'vat' => 0];
            $out[$r->month][$r->kind]['taxable'] += $sign * $split['taxable'];
            $out[$r->month][$r->kind]['vat'] += $sign * $split['vat'];
        }

        return $out;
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

    /** L'ente ha chiuso l'avviso dei 300.000 € per questo anno? */
    public function dismissed(int $year): bool
    {
        return in_array($year, $this->dismissedYears(), true);
    }

    /** @return list<int> gli anni salvati come «2027,2028» */
    private function dismissedYears(): array
    {
        $v = $this->settings->get(self::DISMISSED_KEY);

        return is_string($v) && $v !== '' ? array_map('intval', explode(',', $v)) : [];
    }

    /** Chiude l'avviso dei 300.000 € per l'anno: solo mentre i proventi sono tra 300.000 € e 380.000 €. @throws LedgerError */
    public function dismissWarning(int $year): void
    {
        $y = $this->year($year);
        if (! L398Rules::dismissible($y['counter'])) {
            throw new LedgerError('Si chiude solo l\'avviso dai '.L398Rules::euro($y['limits']['warn']).': dai '.L398Rules::euro($y['limits']['fixed']).' l\'avviso resta.');
        }
        $years = array_unique([...$this->dismissedYears(), $year]);
        sort($years);
        $this->settings->set(self::DISMISSED_KEY, implode(',', $years));
        $this->audit->record('fiscal_regime.warning_closed', 'fiscal_regime', null, ['year' => $year]);
    }

    /**
     * Avvisi per la Bacheca: contatore dei 400.000 € (dai 300.000 € chiudibile, dai 380.000 € fisso), limite superato
     * l'anno prima, versamenti scaduti o vicini.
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
        $cap = L398Rules::euro($now['limits']['cap']);
        if ($now['previous_counter'] === L398Rules::OVER) {
            $out[] = ['kind' => 'previous', 'danger' => true, 'text' => 'L. 398: nel '.($year - 1).' i proventi commerciali hanno superato i '.L398Rules::euro($now['previous_limits']['cap']).': chiedi al commercialista se il regime vale ancora.'];
        }
        if ($now['counter'] === L398Rules::OVER) {
            $out[] = ['kind' => 'over', 'danger' => true, 'text' => 'L. 398: i proventi commerciali del '.$year.' hanno superato i '.$cap.'. Il regime cessa dal mese dopo: parlane subito con il commercialista.'];
        } elseif ($now['counter'] === L398Rules::CLOSE) {
            $out[] = ['kind' => 'close', 'danger' => true, 'text' => 'L. 398: i proventi commerciali del '.$year.' hanno passato i '.L398Rules::euro($now['limits']['fixed']).', il limite è '.$cap.': parlane con il commercialista.'];
        } elseif ($now['counter'] === L398Rules::NEAR && ! $now['dismissed']) {
            $out[] = ['kind' => 'near', 'danger' => false, 'text' => 'L. 398: i proventi commerciali del '.$year.' hanno passato i '.L398Rules::euro($now['limits']['warn']).', il limite è '.$cap.'. L\'avviso si può chiudere dalla pagina della L.398.'];
        }
        $warn = (new DateTimeImmutable($today))->modify('+'.VatRegisters::WARN_DAYS.' days')->format('Y-m-d');
        foreach ([$this->year($year - 1, $today), $now] as $y) {
            foreach ($y['quarters'] as $q) {
                if ($q['ended'] && $q['in_regime'] && $q['paid_on'] === null && $q['due'] <= $warn) {
                    $out[] = ['kind' => 'payment', 'danger' => $q['due'] < $today,
                        'text' => 'L. 398: scadenza del versamento IVA del '.$q['quarter'].'º trimestre '.$y['year'].' '.($q['due'] < $today ? 'passata il ' : 'il ').date('d/m/Y', (int) strtotime($q['due']))
                            .': l\'importo lo calcola il commercialista; segna il versamento quando è fatto.'];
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

    /** I dati dell'add-on, per il ritiro: tipi di provento, versamenti e l'opzione. La prima nota resta. */
    public function purge(): int
    {
        $c = $this->connection();
        $n = $c->table('app.l398_categories')->delete() + $c->table('app.l398_years')->delete();
        $this->settings->set(self::SINCE_KEY, null);
        $this->settings->set(self::DISMISSED_KEY, null);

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
