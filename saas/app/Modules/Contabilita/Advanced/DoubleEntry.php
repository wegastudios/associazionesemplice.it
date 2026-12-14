<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\FundYearClose;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Contabilita\Rules\VatRules;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Partita doppia (add-on Contabilità avanzata, funzione «double_entry», fase F1). DA FAR CONTROLLARE AI CONSULENTI
 * prima di accenderla: il piano dei conti e le fonti stanno in {@see ChartRules}.
 *
 * La prima nota resta la fonte (DATABASE.md §10.1): ogni movimento non annullato dell'anno fiscale diventa una
 * scrittura, ricavata ogni volta e mai salvata, quindi sempre allineata alla prima nota.
 * - incasso: dare la cassa o la banca, avere il conto della categoria (al netto dell'IVA) e l'IVA a debito;
 * - spesa: dare il conto della categoria (al netto dell'IVA) e l'IVA a credito, avere la cassa o la banca; il rimborso
 *   pagato da un fondo va in dare al fondo, perché la spesa è già entrata con l'accantonamento;
 * - storno dell'entrata: dare il conto della categoria d'entrata e l'IVA a debito (con l'aliquota dell'incasso);
 * - giroconto: dare il conto che riceve, avere quello che dà;
 * - apertura: i saldi dei conti a inizio anno contro le riserve di avanzi (fino alla fase F4, che porta lo stato
 *   patrimoniale di partenza completo);
 * - fondi: a fine anno l'accantonamento dell'anno (meno il liberato), come nel rendiconto per cassa.
 * - scritture salvate (fase F2, {@see StoredEntries}): assestamento e scritture libere, con lo storno a inizio anno dopo.
 *
 * @phpstan-import-type Account from ChartRules
 *
 * @phpstan-type Line array{code: string, debit: int, credit: int, detail: string}
 * @phpstan-type Entry array{id: string, date: string, ref: string, description: string, source: string, lines: list<Line>}
 * @phpstan-type Total array{code: string, name: string, nature: string, section: string, debit: int, credit: int, balance: int}
 */
final readonly class DoubleEntry
{
    public const PRIMA_NOTA = 'prima_nota';

    public const OPENING = 'apertura';

    public const FUNDS = 'fondi';

    /** Rimborsi spese approvati e non pagati a fine anno (competenza, 4/12/2026). */
    public const REFUNDS = 'rimborsi';

    /** Il primo anno fiscale tenuto in partita doppia (fase F4); senza, il primo anno fiscale dell'associazione. */
    public const START_KEY = 'contabilita.partita_doppia_dal';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private AddOns $features,
        private FundYearClose $funds,
        private StoredEntries $stored,
        private AssetBook $assets,
        private OrgSettings $settings,
        private FiscalRules $rules,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::DoubleEntry);
    }

    /** Il primo anno della partita doppia: quello scelto, o il primo anno fiscale. */
    public function startYear(): int
    {
        $chosen = $this->settings->get(self::START_KEY);
        if (is_numeric($chosen)) {
            return (int) $chosen;
        }
        $years = $this->years();

        return $years === [] ? (int) now('Europe/Rome')->format('Y') : $years[count($years) - 1]['year'];
    }

    /**
     * Gli anni fiscali tenuti in partita doppia, dal più recente.
     *
     * @return list<array{year: int, starts_on: string, ends_on: string, status: string}>
     */
    public function bookYears(): array
    {
        $start = $this->startYear();

        return array_values(array_filter($this->years(), static fn (array $y): bool => $y['year'] >= $start));
    }

    /**
     * I saldi di fine anno dei conti dello stato patrimoniale (dare meno avere), con il risultato dell'anno nel conto
     * dell'avanzo o disavanzo d'esercizio: sono l'apertura dell'anno dopo.
     *
     * @return array<string, int>
     */
    public function closing(int $year): array
    {
        $trial = $this->trialBalance($year);
        $out = [];
        foreach ($trial['rows'] as $r) {
            $net = $r['debit'] - $r['credit'];
            if ($net !== 0 && ! ChartRules::isEconomic($r['code'])) {
                $out[$r['code']] = $net;
            }
        }
        $out[ChartRules::RESULT] = ($out[ChartRules::RESULT] ?? 0) - $trial['result'];
        if ($out[ChartRules::RESULT] === 0) {
            unset($out[ChartRules::RESULT]);
        }

        return $out;
    }

    /**
     * La fotografia di un anno chiuso, se c'è: le scritture e i nomi dei conti di quando si è chiuso.
     *
     * @return array{journal: list<Entry>, names: array<string, string>}|null
     */
    public function snapshot(int $year): ?array
    {
        $saved = $this->snapshotPayload($year);
        if ($saved === null) {
            return null;
        }

        /** @var array{journal: list<Entry>, names: array<string, string>} $saved */
        return $saved;
    }

    /**
     * Tutto quello che la fotografia di un anno chiuso conserva (scritture, nomi, e dal 3/12/2026 anche Mod. A e B).
     *
     * @return array<mixed>|null
     */
    public function snapshotPayload(int $year): ?array
    {
        $row = $this->connection()->table('app.gl_year_snapshots')->where('fiscal_year', $year)->whereNull('superseded_at')->orderByDesc('version')->first(['payload']);
        if (! is_object($row) || ! is_string($row->payload ?? null)) {
            return null;
        }
        $saved = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);

        return is_array($saved) ? $saved : null;
    }

    /**
     * Gli anni fiscali, dal più recente.
     *
     * @return list<array{year: int, starts_on: string, ends_on: string, status: string}>
     */
    public function years(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.fiscal_years')->orderByDesc('year')->get(['year', 'starts_on', 'ends_on', 'status']) as $r) {
            if (is_object($r) && is_numeric($r->year ?? null) && is_string($r->starts_on ?? null) && is_string($r->ends_on ?? null)) {
                $out[] = ['year' => (int) $r->year, 'starts_on' => substr($r->starts_on, 0, 10), 'ends_on' => substr($r->ends_on, 0, 10), 'status' => is_string($r->status ?? null) ? $r->status : ''];
            }
        }

        return $out;
    }

    /**
     * Il piano dei conti: i conti di base con i sottoconti dell'associazione subito sotto il loro conto.
     *
     * @return list<Account>
     */
    public function chart(): array
    {
        $subs = [];
        foreach ($this->connection()->table('app.gl_subaccounts')->orderBy('code')->get() as $s) {
            if (is_object($s) && is_string($s->code ?? null) && is_string($s->parent_code ?? null) && is_string($s->name ?? null)) {
                $subs[$s->parent_code][] = [$s->code, $s->name];
            }
        }
        $out = [];
        foreach (ChartRules::base() as $a) {
            $out[] = $a;
            $list = $subs[$a['code']] ?? [];
            usort($list, static fn (array $x, array $y): int => self::suffix($x[0]) <=> self::suffix($y[0]));
            foreach ($list as [$code, $name]) {
                $out[] = ['code' => $code, 'name' => $name, 'nature' => $a['nature'], 'section' => $a['section']];
            }
        }

        return $out;
    }

    /** @return array<string, string> codice => nome, di tutti i conti */
    public function names(): array
    {
        return array_column($this->chart(), 'name', 'code');
    }

    /** Aggiunge un sottoconto sotto un conto di base; il codice è il primo numero libero. @throws LedgerError */
    public function addSubaccount(string $parent, string $name): string
    {
        $name = trim($name);
        if (! ChartRules::exists($parent)) {
            throw new LedgerError('Scegli il conto sotto cui aggiungere il sottoconto.');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new LedgerError('Scrivi il nome del sottoconto (al massimo 120 caratteri).');
        }
        $c = $this->connection();
        $used = [];
        foreach ($c->table('app.gl_subaccounts')->where('parent_code', $parent)->pluck('code') as $code) {
            $used[] = is_string($code) ? self::suffix($code) : 0;
        }
        $n = 1;
        while (in_array($n, $used, true)) {
            $n++;
        }
        if ($n > 999) {
            throw new LedgerError('Troppi sottoconti sotto questo conto.');
        }
        $code = $parent.'.'.$n;
        $c->table('app.gl_subaccounts')->insert(['org_id' => $this->context->require()->id, 'code' => $code, 'parent_code' => $parent, 'name' => $name]);
        $this->audit->record('double_entry.subaccount_added', 'app.gl_subaccounts', null, ['code' => $code]);

        return $code;
    }

    /** Toglie un sottoconto non legato a nessuna categoria. @throws LedgerError */
    public function removeSubaccount(string $code): void
    {
        $c = $this->connection();
        if (! $c->table('app.gl_subaccounts')->where('code', $code)->exists()) {
            throw new LedgerError('Sottoconto non trovato.');
        }
        if ($c->table('app.gl_category_accounts')->where('code', $code)->exists()) {
            throw new LedgerError('Il sottoconto è legato a una categoria: cambia prima il conto della categoria.');
        }
        $used = $c->selectOne('SELECT EXISTS (SELECT 1 FROM app.gl_entry_lines l JOIN app.gl_entries e ON e.org_id = l.org_id AND e.id = l.entry_id
            WHERE l.code = ? AND e.voided_at IS NULL) AS used', [$code]);
        if (is_object($used) && (bool) ($used->used ?? false)) {
            throw new LedgerError('Il sottoconto è usato in una scrittura: annullala prima.');
        }
        $c->table('app.gl_subaccounts')->where('code', $code)->delete();
        $this->audit->record('double_entry.subaccount_removed', 'app.gl_subaccounts', null, ['code' => $code]);
    }

    /**
     * Le categorie della prima nota con il loro conto (quello scelto o quello di partenza).
     *
     * @return list<array{id: string, name: string, kind: string, income: bool, code: string, chosen: bool}>
     */
    public function categories(): array
    {
        $out = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT c.id, c.name, c.kind, m.code FROM app.categories c
            LEFT JOIN app.gl_category_accounts m ON m.org_id = c.org_id AND m.category_id = c.id
            WHERE c.deleted_at IS NULL
            ORDER BY c.sort_order, c.name
        SQL) as $r) {
            if (! is_object($r) || ! is_string($r->id ?? null) || ! is_string($r->name ?? null) || ! is_string($r->kind ?? null)) {
                continue;
            }
            $income = in_array($r->kind, ['membership', 'activity_fee', 'donation', 'other_income'], true);
            $code = is_string($r->code ?? null) ? $r->code : null;
            $out[] = ['id' => $r->id, 'name' => $r->name, 'kind' => $r->kind, 'income' => $income, 'code' => $code ?? ChartRules::defaultFor($r->kind, $income), 'chosen' => $code !== null];
        }

        return $out;
    }

    /**
     * Il conto di ogni categoria: solo conti economici del piano. Un codice vuoto torna al conto di partenza.
     *
     * @param  array<string, string|null>  $codes  id della categoria => codice
     *
     * @throws LedgerError
     */
    public function saveCategories(array $codes): void
    {
        $names = $this->names();
        $known = array_column($this->categories(), 'id');
        $c = $this->connection();
        $c->transaction(function () use ($c, $codes, $names, $known): void {
            foreach ($codes as $id => $code) {
                if (! in_array($id, $known, true)) {
                    throw new LedgerError('Categoria non trovata.');
                }
                if ($code === null || $code === '') {
                    $c->table('app.gl_category_accounts')->where('category_id', $id)->delete();

                    continue;
                }
                if (! isset($names[$code]) || ! ChartRules::isEconomic($code)) {
                    throw new LedgerError('Il conto '.$code.' non è un conto del rendiconto gestionale.');
                }
                $c->table('app.gl_category_accounts')->upsert([['org_id' => $this->context->require()->id, 'category_id' => $id, 'code' => $code, 'updated_at' => now()]],
                    ['org_id', 'category_id'], ['code', 'updated_at']);
            }
        });
        $this->audit->record('double_entry.categories_saved', 'app.gl_category_accounts', null, ['count' => count($codes)]);
    }

    /**
     * Le scritture dell'anno fiscale, in ordine di data: apertura, movimenti della prima nota, fondi a fine anno.
     *
     * @return list<Entry>
     */
    public function journal(int $year): array
    {
        $fy = $this->fiscalYear($year);
        // Un anno chiuso si legge dalla sua fotografia: non cambia più, anche se poi cambiano i conti delle categorie.
        if ($fy['status'] === 'closed') {
            $snap = $this->snapshot($year);
            if ($snap !== null) {
                return $snap['journal'];
            }
        }
        // Solo i conti scelti: per gli altri il conto di partenza segue il verso del movimento (le rettifiche di cassa).
        $map = [];
        foreach ($this->categories() as $cat) {
            if ($cat['chosen']) {
                $map[$cat['id']] = $cat['code'];
            }
        }
        $assetTx = $this->assets->txAccounts();
        $payoutExcess = app(FundService::class)->payoutExcess();
        // Quote dei soci ancora da incassare (F): l'incasso della tessera chiude il credito invece di andare a ricavo.
        $duesPaid = app(MemberReceivables::class)->settlements();
        // Rimborsi spese per competenza: il pagamento di un rimborso di un anno prima chiude il debito.
        $refunds = app(RefundAccruals::class);
        $refundsPaid = $refunds->settledIn($fy);
        $open = $this->opening($fy);
        $entries = $open['lines'] === [] ? [] : [$open];
        $fundAccount = $this->fundAccount($fy);
        $moved = $this->fundAccountChange($fy, $fundAccount, $open['lines'], $payoutExcess);
        if ($moved !== null) {
            $entries[] = $moved;
        }
        $transfers = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT t.id, t.tx_date, t.type, t.reversal, t.amount_cents, t.vat_cents, t.vat_rate, o.vat_rate AS original_rate, t.transfer_id,
                   t.description, coalesce(t.document_ref, '') AS ref, a.type AS account_type, a.name AS account_name, t.category_id, c.kind AS category_kind,
                   EXISTS (SELECT 1 FROM app.fund_entries fe WHERE fe.org_id = t.org_id AND fe.tx_id = t.id AND fe.kind = 'payout') AS payout,
                   t.vat_deductible_bp, y.prorata_bp
            FROM app.transactions t
            JOIN app.accounts a ON a.org_id = t.org_id AND a.id = t.account_id
            JOIN app.categories c ON c.org_id = t.org_id AND c.id = t.category_id
            LEFT JOIN app.transactions o ON t.reversal AND o.org_id = t.org_id AND o.id = t.refund_of
            LEFT JOIN app.vat_years y ON y.org_id = t.org_id AND y.year = extract(year FROM t.tx_date)::int
            -- Le voci gratis (0 €, con lo sconto) non spostano denaro: in partita doppia non scrivono nulla.
            WHERE t.fiscal_year = ? AND t.voided_at IS NULL AND t.amount_cents > 0
            ORDER BY t.tx_date, t.created_at, t.id
        SQL, [$year]) as $r) {
            if (! is_object($r)) {
                continue;
            }
            $s = static fn (string $k): string => is_scalar($r->{$k} ?? null) ? (string) $r->{$k} : '';
            $n = static fn (string $k): ?int => is_numeric($r->{$k} ?? null) ? (int) $r->{$k} : null;
            $gross = $n('amount_cents') ?? 0;
            $fin = ChartRules::financialFor($s('account_type'));
            $account = $s('account_name');
            $type = $s('type');
            if ($type === 'transfer_in' || $type === 'transfer_out') {
                $key = $s('transfer_id');
                $transfers[$key] ??= ['id' => $key, 'date' => substr($s('tx_date'), 0, 10), 'ref' => $s('ref'), 'description' => $s('description') !== '' ? $s('description') : 'Giroconto', 'source' => self::PRIMA_NOTA, 'lines' => []];
                $transfers[$key]['lines'][] = ['code' => $fin, 'debit' => $type === 'transfer_in' ? $gross : 0, 'credit' => $type === 'transfer_out' ? $gross : 0, 'detail' => $account];

                continue;
            }
            $kind = $s('category_kind');
            $income = $type === 'income';
            $reversal = (bool) ($r->reversal ?? false);
            $code = $map[$s('category_id')] ?? ChartRules::defaultFor($kind, $income || $reversal);
            // Spesa per un bene del registro dei cespiti: va sul conto del bene, il costo arriva con gli ammortamenti.
            $code = $income || $reversal ? $code : ($assetTx[$s('id')] ?? $code);
            $own = $n('vat_rate');
            $vat = $own !== null ? ($n('vat_cents') ?? 0) : ($reversal ? VatRules::split($gross, $n('original_rate'))['vat'] : 0);
            $net = $gross - $vat;
            $lines = [];
            if ($income) {
                $lines[] = ['code' => $fin, 'debit' => $gross, 'credit' => 0, 'detail' => $account];
                $due = $duesPaid[$s('id')] ?? null;
                $toCredit = $due === null ? 0 : min($net, $due['cents']);
                if ($due !== null && $toCredit > 0) {
                    // Il credito della quota; se era già chiuso come perdita (socio sospeso), una sopravvenienza attiva.
                    $lines[] = ['code' => $due['code'], 'debit' => 0, 'credit' => $toCredit,
                        'detail' => $due['code'] === ChartRules::MEMBER_RECEIVABLE ? 'Quota già tra i crediti' : 'Quota pagata dopo la sospensione'];
                }
                if ($net - $toCredit > 0) {
                    $lines[] = ['code' => $code, 'debit' => 0, 'credit' => $net - $toCredit, 'detail' => ''];
                }
                if ($vat !== 0) {
                    $lines[] = ['code' => ChartRules::VAT_DEBT, 'debit' => 0, 'credit' => $vat, 'detail' => 'IVA'];
                }
            } else {
                if ((bool) ($r->payout ?? false)) {
                    // Regola dei fondi del plugin (2B): la parte pagata oltre l'accantonato è costo, il resto chiude il fondo.
                    // Di competenza di un altro anno (P3, 4/12/2026): là è un accantonamento in più, qui il fondo paga tutto.
                    $x = $payoutExcess[$s('id')] ?? null;
                    $here = $x !== null && $x['date'] >= $fy['starts_on'] && $x['date'] <= $fy['ends_on'];
                    $excess = $here ? min($gross, $x['cents']) : 0;
                    if ($gross - $excess > 0) {
                        $lines[] = ['code' => $fundAccount, 'debit' => $gross - $excess, 'credit' => 0, 'detail' => 'Rimborso pagato dal fondo'];
                    }
                    if ($excess > 0) {
                        $lines[] = ['code' => $code, 'debit' => $excess, 'credit' => 0, 'detail' => 'Rimborso pagato oltre l\'accantonato'
                            .($x !== null && $x['rettifica'] ? ' (rettifica di competenza dell\'anno '.$x['competence'].')' : '')];
                    }
                } else {
                    // IVA detraibile in parte (spesa promiscua, pro-rata dell'anno): la parte che non si detrae è costo.
                    $credit = $reversal ? $vat : VatRules::deductible($vat, $n('vat_deductible_bp'), $n('prorata_bp'));
                    $owed = $refundsPaid[$s('id')] ?? null;
                    $lines[] = $owed !== null
                        ? ['code' => ChartRules::REFUND_DEBT, 'debit' => $net + $vat - $credit, 'credit' => 0, 'detail' => 'Rimborso spese di competenza del '.$owed]
                        : ['code' => $code, 'debit' => $net + $vat - $credit, 'credit' => 0, 'detail' => $reversal ? 'Storno dell\'entrata' : ($credit !== $vat ? 'con l\'IVA non detraibile' : '')];
                    if ($credit !== 0) {
                        $lines[] = ['code' => $reversal ? ChartRules::VAT_DEBT : ChartRules::VAT_CREDIT, 'debit' => $credit, 'credit' => 0, 'detail' => 'IVA'];
                    }
                }
                $lines[] = ['code' => $fin, 'debit' => 0, 'credit' => $gross, 'detail' => $account];
            }
            $entries[] = ['id' => $s('id'), 'date' => substr($s('tx_date'), 0, 10), 'ref' => $s('ref'), 'description' => $s('description'), 'source' => self::PRIMA_NOTA, 'lines' => $lines];
        }
        foreach ($transfers as $t) {
            $entries[] = $t;
        }
        foreach ($this->stored->forYear($fy) as $e) {
            $entries[] = $e;
        }
        foreach ($this->assets->forYear($fy) as $e) {
            $entries[] = $e;
        }
        // Rimborsi oltre l'accantonato di competenza di quest'anno ma pagati in un altro: accantonamento in più (P3).
        $late = 0;
        foreach ($payoutExcess as $x) {
            if ($x['date'] >= $fy['starts_on'] && $x['date'] <= $fy['ends_on'] && ($x['paid'] < $fy['starts_on'] || $x['paid'] > $fy['ends_on'])) {
                $late += $x['cents'];
            }
        }
        $lines = [];
        $net = 0;
        foreach ($this->fundCounterpart($fy, $map, $late) as $code => $cents) {
            $lines[] = ['code' => $code, 'debit' => max(0, $cents), 'credit' => max(0, -$cents), 'detail' => ''];
            $net += $cents;
        }
        if ($net !== 0) {
            $lines[] = ['code' => $fundAccount, 'debit' => max(0, -$net), 'credit' => max(0, $net), 'detail' => ''];
        }
        if ($lines !== []) {
            $entries[] = ['id' => 'fondi-'.$year, 'date' => $fy['ends_on'], 'ref' => '', 'description' => 'Accantonamenti dell\'anno ai fondi per i rimborsi, meno il liberato', 'source' => self::FUNDS, 'lines' => $lines];
        }
        // Rimborsi spese della spesa dell'anno, approvati e non pagati a fine anno: costo dell'anno, debito verso i volontari.
        $unpaid = $refunds->unpaidAt($fy);
        if ($unpaid !== []) {
            $category = $refunds->categoryId();
            $cents = array_sum(array_column($unpaid, 'cents'));
            $entries[] = ['id' => 'rimborsi-'.$year, 'date' => $fy['ends_on'], 'ref' => '', 'description' => 'Rimborsi spese dell\'anno approvati e non ancora pagati', 'source' => self::REFUNDS, 'lines' => [
                ['code' => ($category !== null ? $map[$category] ?? null : null) ?? ChartRules::defaultFor(CategoryKind::MemberReimbursement->value, false), 'debit' => $cents, 'credit' => 0,
                    'detail' => 'Rimborsi n. '.implode(', ', array_column($unpaid, 'number'))],
                ['code' => ChartRules::REFUND_DEBT, 'debit' => 0, 'credit' => $cents, 'detail' => 'Debito verso i volontari'],
            ]];
        }
        usort($entries, static fn (array $a, array $b): int => [$a['date'], $a['source'] !== self::OPENING] <=> [$b['date'], $b['source'] !== self::OPENING]);

        return $entries;
    }

    /**
     * Le voci del rendiconto gestionale che fanno da contropartita ai fondi per i rimborsi ai volontari (D23, titolare
     * 10/12/2026: le sceglie il commercialista dell'ente; vale la scelta alla fine dell'anno). Di partenza tutto in A.6:
     * accantonato meno liberato. La somma è sempre la stessa, quindi il risultato dell'anno non cambia. I rimborsi pagati
     * oltre l'accantonato ($late) sono un costo vero e restano in A.6. DA FAR CONTROLLARE AI CONSULENTI.
     *
     * @param  array{year: int, starts_on: string, ends_on: string, status: string}  $fy
     * @param  array<string, string>  $map  categoria => conto scelto
     * @return array<string, int> conto => dare meno avere, senza gli zeri
     */
    private function fundCounterpart(array $fy, array $map, int $late): array
    {
        $gain = $this->rules->choice(ContabilitaFiscalRules::FUND_RELEASE, $fy['ends_on']) === ContabilitaFiscalRules::FUND_RELEASE_GAIN;
        $f = $this->funds->inPeriod($fy['starts_on'], $fy['ends_on']);
        $out = [ChartRules::ACCRUALS => $late];
        if ($gain) {
            $out[ChartRules::CONTINGENT_GAIN] = -$f['released'];
        }
        if ($this->rules->choice(ContabilitaFiscalRules::FUND_COST, $fy['ends_on']) !== ContabilitaFiscalRules::FUND_COST_REVENUE) {
            $out[ChartRules::ACCRUALS] += $f['accrued'] - ($gain ? 0 : $f['released']);

            return array_filter($out, static fn (int $c): bool => $c !== 0);
        }
        // Per fondo: le quote dell'anno e di sempre per conto del provento, e il resto (somme senza incasso meno il liberato).
        $year = [];
        $ever = [];
        $rest = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT e.fund_id, e.kind, t.category_id, c.kind AS category_kind, sum(e.cents) AS ever,
                   coalesce(sum(e.cents) FILTER (WHERE e.entry_date >= ?), 0) AS year
            FROM app.fund_entries e
            LEFT JOIN app.transactions t ON t.org_id = e.org_id AND t.id = e.tx_id
            LEFT JOIN app.categories c ON c.org_id = t.org_id AND c.id = t.category_id
            WHERE t.voided_at IS NULL AND e.kind IN ('share', 'release') AND e.cents > 0 AND e.entry_date <= ?
            GROUP BY e.fund_id, e.kind, t.category_id, c.kind
            ORDER BY e.fund_id, e.kind, t.category_id
        SQL, [$fy['starts_on'], $fy['ends_on']]) as $r) {
            if (! is_object($r) || ! is_string($r->fund_id ?? null)) {
                continue;
            }
            $id = $r->fund_id;
            $cents = is_numeric($r->year ?? null) ? (int) $r->year : 0;
            $rest[$id] ??= 0;
            if (($r->kind ?? null) === 'release') {
                $rest[$id] -= $gain ? 0 : $cents;
            } elseif (is_string($r->category_id ?? null) && is_string($r->category_kind ?? null)) {
                $code = $map[$r->category_id] ?? ChartRules::defaultFor($r->category_kind, true);
                $year[$code] = ($year[$code] ?? 0) + $cents;
                $ever[$id][$code] = ($ever[$id][$code] ?? 0) + (is_numeric($r->ever ?? null) ? (int) $r->ever : 0);
            } else {
                $rest[$id] += $cents;
            }
        }
        foreach ($year as $code => $cents) {
            $out[$code] = ($out[$code] ?? 0) + $cents;
        }
        foreach ($rest as $id => $cents) {
            $weights = $ever[$id] ?? [];
            if ($cents >= 0 || $weights === []) {
                $out[ChartRules::ACCRUALS] += $cents;

                continue;
            }
            // Liberato: torna ai proventi da cui il fondo è nato, in proporzione; l'ultimo prende l'arrotondamento.
            $left = -$cents;
            $total = array_sum($weights);
            foreach ($weights as $code => $w) {
                $part = $total > 0 ? intdiv($left * $w, $total) : 0;
                $out[$code] = ($out[$code] ?? 0) - $part;
                $left -= $part;
                $total -= $w;
            }
        }
        ksort($out);

        return array_filter($out, static fn (int $c): bool => $c !== 0);
    }

    /**
     * Il conto dei fondi per i rimborsi nell'anno fiscale (D23, titolare 10/12/2026: lo sceglie il commercialista dell'ente).
     * Vale la scelta alla fine dell'anno. Un anno chiuso tiene il conto della sua fotografia; le fotografie di prima della
     * regola non lo dicono, perché c'era solo B.3.
     *
     * @param  array{year: int, starts_on: string, ends_on: string, status: string}  $fy
     */
    public function fundAccount(array $fy): string
    {
        $saved = $fy['status'] === 'closed' ? $this->snapshotPayload($fy['year']) : null;
        if ($saved !== null) {
            $code = $saved['fund_account'] ?? null;

            return is_string($code) ? $code : ChartRules::FUNDS;
        }

        return ContabilitaFiscalRules::FUND_ACCOUNTS[$this->rules->choice(ContabilitaFiscalRules::FUND_ACCOUNT, $fy['ends_on'])] ?? ChartRules::FUNDS;
    }

    /**
     * Quando il conto dei fondi cambia da un anno all'altro, il saldo dei fondi a inizio anno passa dal conto vecchio al
     * nuovo. Si sposta solo la parte dei fondi, mai più di quanto c'è sul conto: lì possono esserci altre voci dell'ente.
     * Nel primo anno della partita doppia il conto vecchio è B.3, se lo stato patrimoniale di partenza lo usa.
     *
     * @param  array{year: int, starts_on: string, ends_on: string, status: string}  $fy
     * @param  list<Line>  $opening
     * @param  array<string, array{cents: int, date: string, paid: string, competence: int, rettifica: bool}>  $payoutExcess
     * @return Entry|null
     */
    private function fundAccountChange(array $fy, string $account, array $opening, array $payoutExcess): ?array
    {
        $old = ChartRules::FUNDS;
        foreach ($this->bookYears() as $y) {
            if ($y['year'] === $fy['year'] - 1) {
                $old = $this->fundAccount($y);
            }
        }
        if ($old === $account) {
            return null;
        }
        $there = 0;
        foreach ($opening as $l) {
            $there += $l['code'] === $old ? $l['credit'] - $l['debit'] : 0;
        }
        $funds = app(FundService::class)->boundAt(date('Y-m-d', (int) strtotime($fy['starts_on'].' -1 day')));
        // Rimborsi oltre l'accantonato già contati negli anni prima e pagati da quest'anno in poi (P3).
        foreach ($payoutExcess as $x) {
            $funds += $x['date'] < $fy['starts_on'] && $x['paid'] >= $fy['starts_on'] ? $x['cents'] : 0;
        }
        $cents = min($there, $funds);
        if ($cents <= 0) {
            return null;
        }

        return ['id' => 'fondi-conto-'.$fy['year'], 'date' => $fy['starts_on'], 'ref' => '', 'description' => 'Fondi per i rimborsi: cambio del conto scelto nelle Regole fiscali', 'source' => self::FUNDS, 'lines' => [
            ['code' => $old, 'debit' => $cents, 'credit' => 0, 'detail' => 'Conto di prima'],
            ['code' => $account, 'debit' => 0, 'credit' => $cents, 'detail' => 'Conto nuovo'],
        ]];
    }

    /**
     * Bilancio di verifica: dare, avere e saldo di ogni conto movimentato, nell'ordine del piano.
     *
     * @param  list<Entry>|null  $journal
     * @return array{rows: list<Total>, debit: int, credit: int, balanced: bool, result: int}
     */
    public function trialBalance(int $year, ?array $journal = null): array
    {
        $sums = [];
        foreach ($journal ?? $this->journal($year) as $e) {
            foreach ($e['lines'] as $l) {
                $sums[$l['code']] ??= [0, 0];
                $sums[$l['code']][0] += $l['debit'];
                $sums[$l['code']][1] += $l['credit'];
            }
        }
        $rows = [];
        $debit = 0;
        $credit = 0;
        $result = 0;
        $chart = $this->chart();
        // Un sottoconto tolto dopo la chiusura dell'anno resta nella fotografia: lo si mostra col suo codice.
        $known = array_column($chart, 'code');
        foreach (array_keys($sums) as $code) {
            $base = ChartRules::baseOf($code);
            if (! in_array($code, $known, true) && $base !== null) {
                foreach ($chart as $a) {
                    if ($a['code'] === $base) {
                        $chart[] = ['code' => $code, 'name' => $code, 'nature' => $a['nature'], 'section' => $a['section']];
                    }
                }
            }
        }
        foreach ($chart as $a) {
            if (! isset($sums[$a['code']])) {
                continue;
            }
            [$d, $c] = $sums[$a['code']];
            $debit += $d;
            $credit += $c;
            if ($a['nature'] === ChartRules::REVENUE) {
                $result += $c - $d;
            } elseif ($a['nature'] === ChartRules::COST) {
                $result -= $d - $c;
            }
            $rows[] = $a + ['debit' => $d, 'credit' => $c, 'balance' => ChartRules::balance($a['code'], $d, $c)];
        }

        return ['rows' => $rows, 'debit' => $debit, 'credit' => $credit, 'balanced' => $debit === $credit, 'result' => $result];
    }

    /**
     * Il mastrino di un conto: le righe dell'anno con il saldo progressivo (col segno della natura del conto).
     *
     * @return list<array{date: string, ref: string, description: string, detail: string, debit: int, credit: int, balance: int}>
     */
    public function ledger(int $year, string $code): array
    {
        $out = [];
        $debit = 0;
        $credit = 0;
        foreach ($this->journal($year) as $e) {
            foreach ($e['lines'] as $l) {
                if ($l['code'] !== $code) {
                    continue;
                }
                $debit += $l['debit'];
                $credit += $l['credit'];
                $out[] = ['date' => $e['date'], 'ref' => $e['ref'], 'description' => $e['description'], 'detail' => $l['detail'], 'debit' => $l['debit'], 'credit' => $l['credit'],
                    'balance' => ChartRules::balance($code, $debit, $credit)];
            }
        }

        return $out;
    }

    /**
     * @return array{year: int, starts_on: string, ends_on: string, status: string}
     *
     * @throws LedgerError
     */
    public function fiscalYear(int $year): array
    {
        foreach ($this->years() as $y) {
            if ($y['year'] === $year) {
                return $y;
            }
        }

        throw new LedgerError('L\'anno fiscale '.$year.' non esiste.');
    }

    public function count(): int
    {
        $c = $this->connection();

        return $c->table('app.gl_subaccounts')->count() + $c->table('app.gl_category_accounts')->count() + $c->table('app.gl_entries')->count() + $this->assets->count()
            + $c->table('app.gl_start_lines')->count() + $c->table('app.gl_year_snapshots')->count();
    }

    /** I dati dell'add-on, per il ritiro: scritture salvate, cespiti, partenza, fotografie, sottoconti e legami delle categorie. La prima nota non si tocca. */
    public function purge(): int
    {
        $c = $this->connection();
        $this->settings->set(self::START_KEY, null);

        return $this->assets->purge() + $c->table('app.gl_entries')->delete() + $c->table('app.gl_start_lines')->delete() + $c->table('app.gl_year_snapshots')->delete()
            + $c->table('app.gl_category_accounts')->delete() + $c->table('app.gl_subaccounts')->delete();
    }

    /**
     * Le righe dello stato patrimoniale di partenza scritte dall'associazione.
     *
     * @return list<Line>
     */
    public function startLines(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.gl_start_lines')->orderBy('line_no')->get() as $l) {
            if (is_object($l) && is_string($l->code ?? null)) {
                $out[] = ['code' => $l->code, 'debit' => is_numeric($l->debit_cents ?? null) ? (int) $l->debit_cents : 0, 'credit' => is_numeric($l->credit_cents ?? null) ? (int) $l->credit_cents : 0,
                    'detail' => is_string($l->detail ?? null) ? $l->detail : ''];
            }
        }

        return $out;
    }

    /**
     * Apertura. Nel primo anno della partita doppia: i saldi dei conti della prima nota, i beni del registro e lo stato
     * patrimoniale di partenza, a pareggio con le riserve di avanzi. Negli anni dopo: i saldi di chiusura dell'anno
     * prima, con il suo risultato in «avanzo/disavanzo d'esercizi precedenti da destinare» finché l'ente non registra la
     * delibera dell'assemblea con una scrittura libera (decisione del titolare, 3/12/2026; da far controllare ai consulenti).
     *
     * @param  array{year: int, starts_on: string, ends_on: string, status: string}  $fy
     * @return Entry
     */
    private function opening(array $fy): array
    {
        $previous = null;
        foreach ($this->years() as $y) {
            if ($y['year'] === $fy['year'] - 1) {
                $previous = $y;
            }
        }
        if ($previous === null || $previous['year'] < $this->startYear()) {
            return $this->startOpening($fy);
        }
        $nets = [];
        foreach ($this->closing($previous['year']) as $code => $net) {
            $code = $code === ChartRules::RESULT ? ChartRules::PENDING_RESULT : $code;
            $nets[$code] = ($nets[$code] ?? 0) + $net;
        }
        $lines = [];
        foreach ($nets as $code => $net) {
            if ($net !== 0) {
                $lines[] = ['code' => (string) $code, 'debit' => max(0, $net), 'credit' => max(0, -$net), 'detail' => ''];
            }
        }

        return ['id' => 'apertura-'.$fy['year'], 'date' => $fy['starts_on'], 'ref' => '', 'description' => 'Apertura: saldi di chiusura del '.$previous['year'], 'source' => self::OPENING, 'lines' => $lines];
    }

    /**
     * @param  array{year: int, starts_on: string, ends_on: string, status: string}  $fy
     * @return Entry
     */
    private function startOpening(array $fy): array
    {
        $lines = [];
        $total = 0;
        foreach ($this->connection()->select(<<<'SQL'
            SELECT a.name, a.type, b.balance_cents - coalesce(m.since_start, 0) AS opening
            FROM app.accounts a
            JOIN app.account_balances b ON b.org_id = a.org_id AND b.account_id = a.id
            LEFT JOIN (
                SELECT account_id, sum(CASE WHEN type IN ('income', 'transfer_in') THEN amount_cents ELSE -amount_cents END) AS since_start
                FROM app.transactions WHERE voided_at IS NULL AND tx_date >= ? GROUP BY account_id
            ) m ON m.account_id = a.id
            ORDER BY a.sort_order, a.name
        SQL, [$fy['starts_on']]) as $r) {
            $cents = is_object($r) && is_numeric($r->opening ?? null) ? (int) $r->opening : 0;
            if ($cents === 0 || ! is_object($r)) {
                continue;
            }
            $total += $cents;
            $lines[] = ['code' => ChartRules::financialFor(is_string($r->type ?? null) ? $r->type : ''), 'debit' => max(0, $cents), 'credit' => max(0, -$cents),
                'detail' => is_string($r->name ?? null) ? $r->name : ''];
        }
        foreach ([...$this->assets->openingLines($fy), ...$this->startLines()] as $l) {
            $total += $l['debit'] - $l['credit'];
            $lines[] = $l;
        }
        if ($total !== 0) {
            $lines[] = ['code' => ChartRules::OPENING, 'debit' => max(0, -$total), 'credit' => max(0, $total), 'detail' => ''];
        }

        return ['id' => 'apertura-'.$fy['year'], 'date' => $fy['starts_on'], 'ref' => '', 'description' => 'Apertura: saldi dei conti a inizio anno', 'source' => self::OPENING, 'lines' => $lines];
    }

    /** Il numero del sottoconto: l'ultima parte del codice. */
    private static function suffix(string $code): int
    {
        $pos = strrpos($code, '.');

        return $pos === false ? 0 : (int) substr($code, $pos + 1);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
