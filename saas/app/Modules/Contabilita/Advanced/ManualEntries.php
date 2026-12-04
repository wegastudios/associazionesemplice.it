<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Contabilita\Rules\EntryTemplates;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Scritture della partita doppia che non muovono denaro (fase F2): modelli di assestamento, scritture libere e
 * assestamento guidato dei risconti. DA FAR CONTROLLARE AI CONSULENTI prima di accendere (fonti in
 * {@see EntryTemplates}). Un anno fiscale chiuso non si tocca.
 *
 * @phpstan-import-type Entry from DoubleEntry
 *
 * @phpstan-type Proposal array{key: string, template: string, label: string, code: string, name: string, cents: int, description: string, done: bool}
 */
final readonly class ManualEntries
{
    public const MAX_LINES = 50;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private DoubleEntry $ledger,
    ) {}

    /**
     * Le scritture salvate dell'anno, annullate comprese, con il modello e lo storno.
     *
     * @return list<array{id: string, date: string, description: string, template: string, reverse_next: bool, voided: bool, lines: list<array{code: string, debit: int, credit: int, detail: string}>}>
     */
    public function list(int $year): array
    {
        $c = $this->connection();
        $lines = [];
        foreach ($c->select('SELECT l.entry_id, l.code, l.debit_cents, l.credit_cents, l.detail FROM app.gl_entry_lines l
            JOIN app.gl_entries e ON e.org_id = l.org_id AND e.id = l.entry_id WHERE e.fiscal_year = ? ORDER BY l.entry_id, l.line_no', [$year]) as $l) {
            if (is_object($l) && is_string($l->entry_id ?? null) && is_string($l->code ?? null)) {
                $lines[$l->entry_id][] = ['code' => $l->code, 'debit' => is_numeric($l->debit_cents ?? null) ? (int) $l->debit_cents : 0,
                    'credit' => is_numeric($l->credit_cents ?? null) ? (int) $l->credit_cents : 0, 'detail' => is_string($l->detail ?? null) ? $l->detail : ''];
            }
        }
        $out = [];
        foreach ($c->table('app.gl_entries')->where('fiscal_year', $year)->orderBy('entry_date')->orderBy('created_at')->get() as $r) {
            if (! is_object($r) || ! is_string($r->id ?? null) || ! is_string($r->entry_date ?? null) || ! is_string($r->description ?? null) || ! is_string($r->template ?? null)) {
                continue;
            }
            $out[] = ['id' => $r->id, 'date' => substr($r->entry_date, 0, 10), 'description' => $r->description, 'template' => $r->template,
                'reverse_next' => (bool) ($r->reverse_next ?? false), 'voided' => ($r->voided_at ?? null) !== null, 'lines' => $lines[$r->id] ?? []];
        }

        return $out;
    }

    /**
     * Una scrittura da modello: il conto economico scelto contro il conto fisso del modello.
     *
     * @throws LedgerError
     */
    public function addFromTemplate(int $year, string $date, string $description, string $template, string $code, int $cents, ?string $proposal = null): string
    {
        $t = EntryTemplates::get($template) ?? throw new LedgerError('Scegli il modello della scrittura.');
        $names = $this->ledger->names();
        if (! isset($names[$code]) || ChartRules::nature($code) !== $t['economic']) {
            throw new LedgerError($t['economic'] === ChartRules::COST ? 'Scegli un conto di costo.' : 'Scegli un conto di ricavo.');
        }
        if ($cents <= 0) {
            throw new LedgerError('L\'importo deve essere maggiore di zero.');
        }
        $lines = [];
        foreach (EntryTemplates::lines($template, $code, $cents) as $l) {
            $lines[] = $l + ['detail' => ''];
        }

        return $this->save($year, $date, $description === '' ? $t['label'] : $description, $template, $lines, $t['reverse'], $proposal);
    }

    /**
     * La quota di un socio ancora da incassare (F, decisione del titolare 4/12/2026): credito verso il socio contro il
     * ricavo scelto, alla fine dell'anno. Non si storna l'anno dopo: la chiude l'incasso della tessera di quell'anno.
     * Una sola per socio e anno (chiave della proposta «quota:<persona>»). DA FAR CONTROLLARE AI CONSULENTI.
     *
     * @throws LedgerError
     */
    public function addMemberReceivable(int $year, string $description, string $code, int $cents, string $personId, string $name): string
    {
        $names = $this->ledger->names();
        if (! isset($names[$code]) || ChartRules::nature($code) !== ChartRules::REVENUE) {
            throw new LedgerError('Scegli un conto di ricavo.');
        }
        if ($cents <= 0) {
            throw new LedgerError('La quota di '.$name.' deve essere maggiore di zero.');
        }
        $proposal = MemberReceivables::PREFIX.$personId;
        if ($this->connection()->table('app.gl_entries')->where('fiscal_year', $year)->where('proposal', $proposal)->whereNull('voided_at')->exists()) {
            throw new LedgerError('La quota di '.$name.' è già tra i crediti dell\'anno.');
        }
        $lines = [];
        foreach (EntryTemplates::lines('member_receivable', $code, $cents) as $l) {
            $lines[] = $l + ['detail' => $l['code'] === $code ? '' : $name];
        }

        return $this->save($year, $this->ledger->fiscalYear($year)['ends_on'], $description, 'member_receivable', $lines, false, $proposal);
    }

    /**
     * Il credito di una quota chiuso come perdita quando il socio viene sospeso (decisione del titolare 4/12/2026):
     * perdite su crediti (oneri diversi) contro il credito verso il socio. Una sola per credito («perdita:<scrittura>»).
     * DA FAR CONTROLLARE AI CONSULENTI.
     *
     * @throws LedgerError
     */
    public function addReceivableLoss(int $year, string $date, string $description, int $cents, string $creditEntryId, string $name): string
    {
        $proposal = MemberReceivables::LOSS.$creditEntryId;
        if ($this->connection()->table('app.gl_entries')->where('proposal', $proposal)->whereNull('voided_at')->exists()) {
            throw new LedgerError('Il credito di '.$name.' è già chiuso.');
        }

        return $this->save($year, $date, $description, 'member_receivable_loss', [
            ['code' => ChartRules::CONTINGENT_LOSS, 'debit' => $cents, 'credit' => 0, 'detail' => $name],
            ['code' => ChartRules::MEMBER_RECEIVABLE, 'debit' => 0, 'credit' => $cents, 'detail' => $name],
        ], false, $proposal);
    }

    /**
     * Una scrittura libera: almeno due righe, ognuna o in dare o in avere, con dare e avere uguali.
     *
     * @param  list<array{code: string, debit: int, credit: int, detail: string}>  $lines
     *
     * @throws LedgerError
     */
    public function addFree(int $year, string $date, string $description, array $lines, bool $reverseNext): string
    {
        $names = $this->ledger->names();
        $debit = 0;
        $credit = 0;
        $clean = [];
        foreach ($lines as $i => $l) {
            if ($l['debit'] === 0 && $l['credit'] === 0) {
                continue;
            }
            if (! isset($names[$l['code']])) {
                throw new LedgerError('Riga '.($i + 1).': scegli un conto del piano.');
            }
            if ($l['debit'] < 0 || $l['credit'] < 0 || ($l['debit'] > 0 && $l['credit'] > 0)) {
                throw new LedgerError('Riga '.($i + 1).': scrivi l\'importo o in dare o in avere.');
            }
            $debit += $l['debit'];
            $credit += $l['credit'];
            $clean[] = $l;
        }
        if (count($clean) < 2 || count($clean) > self::MAX_LINES) {
            throw new LedgerError('Servono almeno due righe (al massimo '.self::MAX_LINES.').');
        }
        if ($debit !== $credit) {
            throw new LedgerError('Dare e avere non coincidono.');
        }
        if (trim($description) === '') {
            throw new LedgerError('Scrivi la descrizione della scrittura.');
        }

        return $this->save($year, $date, $description, EntryTemplates::FREE, $clean, $reverseNext, null);
    }

    /** @throws LedgerError */
    public function void(string $id): void
    {
        $c = $this->connection();
        $row = $c->table('app.gl_entries')->where('id', $id)->whereNull('voided_at')->first(['fiscal_year']);
        if (! is_object($row) || ! is_numeric($row->fiscal_year ?? null)) {
            throw new LedgerError('Scrittura non trovata.');
        }
        $this->open((int) $row->fiscal_year);
        $c->table('app.gl_entries')->where('id', $id)->update(['voided_at' => now()]);
        $this->audit->record('double_entry.entry_voided', 'app.gl_entries', null, ['id' => $id]);
    }

    /**
     * Assestamento guidato: i risconti proposti dai movimenti dell'anno con il mese di competenza nell'anno dopo, per conto.
     * Incassi (meno gli storni) → risconto passivo; spese (non pagate da un fondo) → risconto attivo.
     *
     * @return list<Proposal>
     */
    public function proposals(int $year): array
    {
        $fy = $this->ledger->fiscalYear($year);
        $map = [];
        foreach ($this->ledger->categories() as $cat) {
            if ($cat['chosen']) {
                $map[$cat['id']] = $cat['code'];
            }
        }
        $sums = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT t.category_id, c.kind, t.type, t.reversal, sum(t.amount_cents - t.vat_cents) AS net
            FROM app.transactions t
            JOIN app.categories c ON c.org_id = t.org_id AND c.id = t.category_id
            WHERE t.fiscal_year = ? AND t.voided_at IS NULL AND t.type IN ('income', 'expense') AND t.competence_month > ?
              AND NOT EXISTS (SELECT 1 FROM app.fund_entries fe WHERE fe.org_id = t.org_id AND fe.tx_id = t.id AND fe.kind = 'payout')
            GROUP BY t.category_id, c.kind, t.type, t.reversal
        SQL, [$year, substr($fy['ends_on'], 0, 7)]) as $r) {
            if (! is_object($r) || ! is_string($r->category_id ?? null) || ! is_string($r->kind ?? null) || ! is_numeric($r->net ?? null)) {
                continue;
            }
            $income = ($r->type ?? '') === 'income';
            $reversal = (bool) ($r->reversal ?? false);
            $code = $map[$r->category_id] ?? ChartRules::defaultFor($r->kind, $income || $reversal);
            $template = $income || $reversal ? 'deferred_income' : 'prepaid_expense';
            $sums[$template.':'.$code] = ($sums[$template.':'.$code] ?? 0) + ($reversal ? -(int) $r->net : (int) $r->net);
        }
        $done = [];
        foreach ($this->connection()->table('app.gl_entries')->where('fiscal_year', $year)->whereNull('voided_at')->whereNotNull('proposal')->pluck('proposal') as $p) {
            if (is_string($p)) {
                $done[$p] = true;
            }
        }
        $names = $this->ledger->names();
        $out = [];
        ksort($sums);
        foreach ($sums as $key => $cents) {
            [$template, $code] = explode(':', $key, 2);
            if ($cents <= 0 || ! isset($names[$code])) {
                continue;
            }
            $label = EntryTemplates::get($template)['label'] ?? '';
            $out[] = ['key' => $key, 'template' => $template, 'label' => $label, 'code' => $code, 'name' => $names[$code], 'cents' => $cents,
                'description' => $label.': movimenti del '.$year.' di competenza dell\'anno dopo ('.$names[$code].')', 'done' => isset($done[$key])];
        }

        return $out;
    }

    /**
     * Registra le proposte scelte, all'ultimo giorno dell'anno; quelle già registrate si saltano.
     *
     * @param  list<string>  $keys
     *
     * @throws LedgerError
     */
    public function acceptProposals(int $year, array $keys): int
    {
        $fy = $this->ledger->fiscalYear($year);
        $made = 0;
        foreach ($this->proposals($year) as $p) {
            if ($p['done'] || ! in_array($p['key'], $keys, true)) {
                continue;
            }
            $this->addFromTemplate($year, $fy['ends_on'], $p['description'], $p['template'], $p['code'], $p['cents'], $p['key']);
            $made++;
        }

        return $made;
    }

    public function count(): int
    {
        return $this->connection()->table('app.gl_entries')->count();
    }

    /**
     * @param  list<array{code: string, debit: int, credit: int, detail: string}>  $lines
     *
     * @throws LedgerError
     */
    private function save(int $year, string $date, string $description, string $template, array $lines, bool $reverseNext, ?string $proposal): string
    {
        $fy = $this->open($year);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || $date < $fy['starts_on'] || $date > $fy['ends_on']) {
            throw new LedgerError('La data deve stare nell\'anno fiscale '.$year.'.');
        }
        $description = trim($description);
        if (mb_strlen($description) > 200) {
            throw new LedgerError('La descrizione è troppo lunga (al massimo 200 caratteri).');
        }
        $id = (string) Str::uuid();
        $org = $this->context->require()->id;
        $c = $this->connection();
        $c->transaction(function () use ($c, $org, $id, $year, $date, $description, $template, $lines, $reverseNext, $proposal): void {
            $c->table('app.gl_entries')->insert(['org_id' => $org, 'id' => $id, 'fiscal_year' => $year, 'entry_date' => $date, 'description' => $description,
                'template' => $template, 'reverse_next' => $reverseNext, 'proposal' => $proposal]);
            $rows = [];
            foreach ($lines as $i => $l) {
                $rows[] = ['org_id' => $org, 'entry_id' => $id, 'line_no' => $i + 1, 'code' => $l['code'], 'debit_cents' => $l['debit'], 'credit_cents' => $l['credit'],
                    'detail' => mb_substr(trim($l['detail']), 0, 120)];
            }
            $c->table('app.gl_entry_lines')->insert($rows);
        });
        $this->audit->record('double_entry.entry_added', 'app.gl_entries', null, ['id' => $id, 'template' => $template]);

        return $id;
    }

    /**
     * @return array{year: int, starts_on: string, ends_on: string, status: string}
     *
     * @throws LedgerError
     */
    private function open(int $year): array
    {
        $fy = $this->ledger->fiscalYear($year);
        if ($fy['status'] !== 'open') {
            throw new LedgerError('L\'anno fiscale '.$year.' è chiuso: le sue scritture non si cambiano.');
        }

        return $fy;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
