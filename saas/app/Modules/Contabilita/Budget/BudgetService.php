<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Budget;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Rules\BudgetRules;
use App\Modules\Contabilita\Rules\ProvisionalRules;
use App\Modules\Core\Contracts\OrgContext;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Bilancio preventivo (add-on Tesoreria, dal plugin Budget): per ogni anno fiscale le voci di entrata e di uscita per
 * categoria, messe a confronto con il consuntivo della prima nota. Il consuntivo segue il rendiconto per cassa: movimenti
 * non stornati, giroconti esclusi, e gli storni dell'entrata (restituzioni di incassi) tolti dalla loro voce d'entrata.
 * Il preventivo di un anno fiscale chiuso non si tocca più (lo controlla anche il database). Le regole pure stanno in
 * {@see BudgetRules}.
 *
 * @phpstan-import-type Row from BudgetRules
 * @phpstan-import-type Totals from BudgetRules
 *
 * @phpstan-type Budget array{id: string, year: int, title: string, notes: string, status: string, approved_on: string|null, approved_by: string|null, closed: bool}
 * @phpstan-type BudgetLine array{category_id: string, type: string, planned: int, notes: string}
 * @phpstan-type NamedRow array{category_id: string, type: string, planned: int, actual: int, diff: int, percent: int|null, status: string, name: string, notes: string}
 */
final readonly class BudgetService
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private Auth $auth,
    ) {}

    // ---------- Preventivi ----------

    /** @return list<Budget> dal più recente */
    public function all(): array
    {
        $closed = $this->closedYears();

        return array_values($this->connection()->table('app.budgets')->orderByDesc('year')->get()
            ->map(fn (object $r): array => $this->row($r, $closed))->all());
    }

    /** @return Budget|null */
    public function get(string $id): ?array
    {
        $r = Str::isUuid($id) ? $this->connection()->table('app.budgets')->where('id', $id)->first() : null;

        return $r === null ? null : $this->row($r, $this->closedYears());
    }

    /** @return Budget|null */
    public function byYear(int $year): ?array
    {
        $r = $this->connection()->table('app.budgets')->where('year', $year)->first();

        return $r === null ? null : $this->row($r, $this->closedYears());
    }

    /**
     * Crea un preventivo (id null) o ne cambia anno, titolo e note.
     *
     * @throws LedgerError
     */
    public function save(?string $id, int $year, string $title, string $notes): string
    {
        if (! BudgetRules::validYear($year)) {
            throw new LedgerError('Indica l\'anno fiscale del preventivo.');
        }
        $old = $id === null ? null : ($this->get($id) ?? throw new LedgerError('Preventivo non trovato.'));
        $this->assertOpen($year);
        $title = mb_substr(trim($title), 0, 190);
        $data = ['year' => $year, 'title' => $title === '' ? 'Preventivo '.$year : $title, 'notes' => mb_substr(trim($notes), 0, 5000)];
        // Controllo prima di scrivere: in Postgres una violazione di unicità ferma il resto della transazione.
        $same = $this->connection()->table('app.budgets')->where('year', $year);
        if ($old !== null) {
            $same->where('id', '<>', $old['id']);
        }
        if ($same->exists()) {
            throw new LedgerError('Esiste già un preventivo per l\'anno fiscale '.$year.'.');
        }
        try {
            if ($old !== null) {
                $this->assertEditable($old);
                if ($old['status'] === BudgetRules::APPROVED && $old['year'] !== $year) {
                    throw new LedgerError('Un preventivo approvato non cambia anno: riaprilo prima.');
                }
                $this->connection()->table('app.budgets')->where('id', $old['id'])->update($data + ['updated_at' => now()]);
                $id = $old['id'];
            } else {
                $id = (string) Str::uuid();
                $this->connection()->table('app.budgets')->insert($data + ['id' => $id, 'org_id' => $this->context->require()->id, 'status' => BudgetRules::DRAFT, 'created_by' => $this->userId()]);
            }
        } catch (UniqueConstraintViolationException) {
            throw new LedgerError('Esiste già un preventivo per l\'anno fiscale '.$year.'.');
        }
        $this->audit->record($old !== null ? 'budget.updated' : 'budget.created', 'app.budgets', $id, ['year' => $year]);

        return $id;
    }

    /** @throws LedgerError */
    public function delete(string $id): void
    {
        $b = $this->get($id) ?? throw new LedgerError('Preventivo non trovato.');
        $this->assertEditable($b);
        if ($b['status'] === BudgetRules::APPROVED) {
            throw new LedgerError('Un preventivo approvato non si elimina: riaprilo prima.');
        }
        $this->connection()->table('app.budgets')->where('id', $id)->delete();
        $this->audit->record('budget.deleted', 'app.budgets', $id, ['year' => $b['year']]);
    }

    // ---------- Voci ----------

    /**
     * Categorie utilizzabili in un preventivo (non cancellate, senza la rettifica di cassa), nell'ordine della prima nota.
     *
     * @return array<string, array{name: string, type: string}> id => nome e tipo
     */
    public function categories(bool $withDeleted = false): array
    {
        $q = $this->connection()->table('app.categories')->orderBy('sort_order')->orderBy('name');
        if (! $withDeleted) {
            $q->whereNull('deleted_at');
        }
        $out = [];
        foreach ($q->get(['id', 'name', 'kind']) as $c) {
            $type = BudgetRules::typeOfKind(is_string($c->kind ?? null) ? $c->kind : '');
            if ($type !== null && is_string($c->id ?? null) && is_string($c->name ?? null)) {
                $out[$c->id] = ['name' => $c->name, 'type' => $type];
            }
        }

        return $out;
    }

    /** @return list<BudgetLine> */
    public function lines(string $id): array
    {
        $out = [];
        foreach ($this->connection()->table('app.budget_lines')->where('budget_id', $id)->get(['category_id', 'type', 'planned_cents', 'notes']) as $l) {
            $out[] = [
                'category_id' => is_string($l->category_id ?? null) ? $l->category_id : '',
                'type' => is_string($l->type ?? null) ? $l->type : BudgetRules::EXPENSE,
                'planned' => is_numeric($l->planned_cents ?? null) ? (int) $l->planned_cents : 0,
                'notes' => is_string($l->notes ?? null) ? $l->notes : '',
            ];
        }

        return $out;
    }

    /**
     * Sostituisce le voci. Gli importi sono quelli scritti nel modulo («1.200,50»); le voci vuote o a zero non si salvano.
     *
     * @param  array<array-key, mixed>  $amounts  category_id => importo scritto
     * @param  array<array-key, mixed>  $notes  category_id => nota
     * @return int voci salvate
     *
     * @throws LedgerError
     */
    public function setLines(string $id, array $amounts, array $notes = []): int
    {
        $b = $this->get($id) ?? throw new LedgerError('Preventivo non trovato.');
        $this->assertEditable($b);
        if ($b['status'] === BudgetRules::APPROVED) {
            throw new LedgerError('Il preventivo è approvato: riaprilo per modificare le voci.');
        }
        $cats = $this->categories();
        $rows = [];
        foreach ($amounts as $cid => $raw) {
            $cid = (string) $cid;
            $raw = is_scalar($raw) ? trim((string) $raw) : '';
            if ($raw === '' || ! isset($cats[$cid])) {
                continue;
            }
            $cents = Money::parse($raw);
            if ($cents === null || $cents < 0 || $cents > BudgetRules::MAX_CENTS) {
                throw new LedgerError('Importo non valido per «'.$cats[$cid]['name'].'».');
            }
            if ($cents > 0) {
                $note = $notes[$cid] ?? '';
                $rows[] = ['org_id' => $this->context->require()->id, 'budget_id' => $id, 'category_id' => $cid, 'type' => $cats[$cid]['type'],
                    'planned_cents' => $cents, 'notes' => mb_substr(trim(is_scalar($note) ? (string) $note : ''), 0, 255)];
            }
        }
        $this->connection()->transaction(function () use ($id, $rows): void {
            $this->connection()->table('app.budget_lines')->where('budget_id', $id)->delete();
            if ($rows !== []) {
                $this->connection()->table('app.budget_lines')->insert($rows);
            }
            $this->connection()->table('app.budgets')->where('id', $id)->update(['updated_at' => now()]);
        });
        $this->audit->record('budget.lines', 'app.budgets', $id, ['lines' => count($rows)]);

        return count($rows);
    }

    // ---------- Consuntivo ----------

    /**
     * Entrate e uscite dell'anno fiscale dalla prima nota, per categoria (come nel rendiconto per cassa: lo storno di un
     * incasso si sottrae dalla sua voce d'entrata).
     *
     * @return array<string, int> category_id => centesimi
     */
    public function actuals(int $year, ?string $to = null): array
    {
        $out = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT t.category_id, sum(CASE WHEN t.reversal THEN -t.amount_cents ELSE t.amount_cents END) AS cents
            FROM app.transactions t
            WHERE t.fiscal_year = ? AND t.voided_at IS NULL AND t.type IN ('income', 'expense') AND (?::date IS NULL OR t.tx_date <= ?::date)
            GROUP BY t.category_id
        SQL, [$year, $to, $to]) as $r) {
            if (is_object($r) && is_string($r->category_id ?? null) && is_numeric($r->cents ?? null)) {
                $out[$r->category_id] = (int) $r->cents;
            }
        }

        return $out;
    }

    /**
     * Il preventivo messo a confronto con il consuntivo, voce per voce (con il nome della categoria): prima le entrate,
     * poi le uscite, per nome. Con $to e $completedMonths (rendiconto provvisorio): consuntivo fino a quella data contro la
     * quota del preventivo per i mesi conclusi.
     *
     * @return array{rows: list<NamedRow>, totals: Totals}
     *
     * @throws LedgerError
     */
    public function compare(string $id, ?string $to = null, ?int $completedMonths = null): array
    {
        $b = $this->get($id) ?? throw new LedgerError('Preventivo non trovato.');
        $cats = $this->categories(withDeleted: true);
        $types = array_map(static fn (array $c): string => $c['type'], $cats);
        $lines = $this->lines($id);
        $notes = [];
        foreach ($lines as $l) {
            $notes[$l['category_id']] = $l['notes'];
        }
        $rows = [];
        foreach (BudgetRules::merge(array_map(static fn (array $l): array => ['category_id' => $l['category_id'], 'type' => $l['type'], 'planned' => $completedMonths === null ? $l['planned'] : ProvisionalRules::plannedShare($l['planned'], $completedMonths)], $lines), $this->actuals($b['year'], $to), $types) as $r) {
            $rows[] = $r + ['name' => $cats[$r['category_id']]['name'] ?? 'Categoria eliminata', 'notes' => $notes[$r['category_id']] ?? ''];
        }
        usort($rows, static fn (array $a, array $c): int => [$a['type'] === BudgetRules::INCOME ? 0 : 1, $a['name']] <=> [$c['type'] === BudgetRules::INCOME ? 0 : 1, $c['name']]);

        return ['rows' => $rows, 'totals' => BudgetRules::totals($rows)];
    }

    // ---------- Copia, approvazione ----------

    /**
     * Riempie le voci di un preventivo in preparazione partendo dall'anno fiscale prima: dal suo preventivo oppure dal suo
     * consuntivo, con una variazione in percentuale. Sostituisce le voci presenti.
     *
     * @param  'budget'|'actual'  $source
     *
     * @throws LedgerError
     */
    public function copyFromPrevious(string $id, string $source, int $percent): int
    {
        $b = $this->get($id);
        if ($b === null || $b['status'] !== BudgetRules::DRAFT) {
            throw new LedgerError('Puoi copiare le voci solo in un preventivo in preparazione.');
        }
        $prev = $b['year'] - 1;
        $amounts = [];
        if ($source === 'budget') {
            $pb = $this->byYear($prev) ?? throw new LedgerError('Non c\'è un preventivo per l\'anno fiscale '.$prev.'.');
            foreach ($this->lines($pb['id']) as $l) {
                $amounts[$l['category_id']] = $l['planned'];
            }
        } else {
            $amounts = $this->actuals($prev);
        }
        $cats = $this->categories();
        $in = [];
        foreach ($amounts as $cid => $cents) {
            if (isset($cats[$cid]) && $cents > 0) {
                $in[$cid] = Money::plain(BudgetRules::scale($cents, $percent));
            }
        }
        if ($in === []) {
            throw new LedgerError('L\'anno fiscale '.$prev.' non ha voci da copiare.');
        }

        return $this->setLines($id, $in);
    }

    /**
     * Segna il preventivo come approvato, con la data e chi l'ha approvato (per esempio «Assemblea dei soci»).
     *
     * @throws LedgerError
     */
    public function approve(string $id, string $date, string $approvedBy): void
    {
        $b = $this->get($id);
        if ($b === null || $b['status'] !== BudgetRules::DRAFT) {
            throw new LedgerError('Il preventivo è già approvato.');
        }
        $this->assertEditable($b);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dt === false || $dt->format('Y-m-d') !== $date) {
            throw new LedgerError('Indica la data di approvazione.');
        }
        if ($this->lines($id) === []) {
            throw new LedgerError('Il preventivo non ha voci.');
        }
        $by = mb_substr(trim($approvedBy), 0, 255);
        $this->connection()->table('app.budgets')->where('id', $id)->where('status', BudgetRules::DRAFT)
            ->update(['status' => BudgetRules::APPROVED, 'approved_on' => $date, 'approved_by' => $by === '' ? null : $by, 'updated_at' => now()]);
        $this->audit->record('budget.approved', 'app.budgets', $id, ['year' => $b['year'], 'approved_on' => $date]);
    }

    /** @throws LedgerError */
    public function reopen(string $id): void
    {
        $b = $this->get($id);
        if ($b === null || $b['status'] !== BudgetRules::APPROVED) {
            throw new LedgerError('Il preventivo non è approvato.');
        }
        $this->assertEditable($b);
        $this->connection()->table('app.budgets')->where('id', $id)
            ->update(['status' => BudgetRules::DRAFT, 'approved_on' => null, 'approved_by' => null, 'updated_at' => now()]);
        $this->audit->record('budget.reopened', 'app.budgets', $id, ['year' => $b['year']]);
    }

    /**
     * Quante spese hanno superato il preventivo (o non erano previste) nell'anno fiscale indicato. Zero se non c'è un
     * preventivo approvato.
     */
    public function overCount(int $year): int
    {
        $b = $this->byYear($year);
        if ($b === null || $b['status'] !== BudgetRules::APPROVED) {
            return 0;
        }
        $n = 0;
        foreach ($this->compare($b['id'])['rows'] as $r) {
            if ($r['type'] === BudgetRules::EXPENSE && in_array($r['status'], [BudgetRules::OVER, BudgetRules::UNPLANNED], true)) {
                $n++;
            }
        }

        return $n;
    }

    // ---------- Interni ----------

    /** @param Budget $b */
    private function assertEditable(array $b): void
    {
        if ($b['closed']) {
            throw new LedgerError('L\'anno fiscale '.$b['year'].' è chiuso: il suo preventivo non si modifica.');
        }
    }

    private function assertOpen(int $year): void
    {
        if (in_array($year, $this->closedYears(), true)) {
            throw new LedgerError('L\'anno fiscale '.$year.' è chiuso: il suo preventivo non si modifica.');
        }
    }

    /** @return list<int> */
    private function closedYears(): array
    {
        return array_values(array_map(static fn (mixed $y): int => is_numeric($y) ? (int) $y : 0,
            $this->connection()->table('app.fiscal_years')->where('status', 'closed')->pluck('year')->all()));
    }

    /**
     * @param  list<int>  $closed
     * @return Budget
     */
    private function row(object $r, array $closed): array
    {
        $s = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $year = is_numeric($r->year ?? null) ? (int) $r->year : 0;

        return [
            'id' => $s($r->id ?? ''),
            'year' => $year,
            'title' => $s($r->title ?? ''),
            'notes' => $s($r->notes ?? ''),
            'status' => $s($r->status ?? BudgetRules::DRAFT),
            'approved_on' => is_string($r->approved_on ?? null) ? substr($r->approved_on, 0, 10) : null,
            'approved_by' => is_string($r->approved_by ?? null) ? $r->approved_by : null,
            'closed' => in_array($year, $closed, true),
        ];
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
