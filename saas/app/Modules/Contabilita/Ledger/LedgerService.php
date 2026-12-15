<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\AccountType;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\FundRules;
use App\Modules\Contabilita\Contracts\FundShare;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Contracts\ReceiptHold;
use App\Modules\Contabilita\Contracts\ReceiptIssued;
use App\Modules\Contabilita\Contracts\TransactionVoided;
use App\Modules\Contabilita\Contracts\TxType;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Receipts\ReceiptFiles;
use App\Modules\Contabilita\Rules\CollectionFee;
use App\Modules\Contabilita\Rules\Vat;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgFiscal;
use Closure;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * Prima nota in partita singola (dal LedgerService del plugin). Qui si controllano i dati dell'operatore; le regole che
 * non devono mai saltare (esercizio aperto, conto aperto, immutabilità, saldi) le fa rispettare il database.
 *
 * @phpstan-type Known array{accounts: array<string, array{type: string, closed: bool}>, categories: array<string, string>, people: array<string, true>, activities: array<string, true>}
 */
final readonly class LedgerService implements Ledger
{
    /** Inizio della descrizione di ogni storno dell'entrata. */
    public const REVERSAL_PREFIX = 'Storno: ';

    /**
     * Il nome (una forma, «Nome Cognome» o «Cognome Nome») nelle descrizioni dei movimenti di ALTRE persone, negli anni
     * fiscali aperti e senza ricevuta emessa. Il valore nuovo è la stessa espressione con cui la guardia
     * app.transaction_guard() calcola quello atteso (migrazione transaction_descriptions_anonymized_others): caratteri
     * speciali presi alla lettera, lo spazio diventa \s+, senza distinguere maiuscole e minuscole, poi 255 caratteri.
     */
    private const OTHERS_SQL = <<<'SQL'
        UPDATE app.transactions t
        SET description = left(regexp_replace(t.description, x.p, '[anonimizzato]', 'gi'), 255)
        FROM (SELECT regexp_replace(regexp_replace(?::text, '([.^$*+?(){}|\[\]\\])', '\\\1', 'g'), ' ', '\\s+', 'g') AS p) x
        WHERE t.receipt_id IS NULL AND t.description ~* x.p
          AND t.person_id IS DISTINCT FROM ?::uuid AND t.payer_person_id IS DISTINCT FROM ?::uuid
          AND EXISTS (SELECT 1 FROM app.fiscal_years f WHERE f.org_id = t.org_id AND f.year = t.fiscal_year AND f.status = 'open')
        RETURNING t.id
        SQL;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private FiscalYearService $years,
        private AuditLog $audit,
        private Auth $auth,
        private OrgFiscal $fiscal,
        private OverdraftNotices $overdraft,
    ) {}

    /** Senza partita IVA l'IVA non si applica mai; con la partita IVA solo le aliquote scelte nell'Aspetto fiscale (lo 0 è «IVA esente»). */
    private function assertVat(?int $rate, string $prefix): void
    {
        if ($this->fiscal->allows($rate)) {
            return;
        }
        throw new LedgerError($prefix.($this->fiscal->hasVat()
            ? 'l\'aliquota IVA '.$rate.'% non è tra quelle scelte in Aspetto fiscale.'
            : 'senza partita IVA non si può applicare l\'IVA.'));
    }

    public function recordIncome(Income $income): array
    {
        [$method, $lines] = $this->checkIncome($income, null);

        $result = $this->transaction(function () use ($income, $method, $lines): array {
            $year = $this->years->yearFor($income->date);
            $receiptId = null;
            $receiptLabel = null;

            // Con ReceiptHold l'incasso si registra subito ma la ricevuta si emette dopo (issueReceipt).
            $held = $income->receipt && ReceiptHold::active();
            if ($income->receipt && ! $held) {
                $number = $this->nextNumber('receipt', $year);
                $receiptId = Str::uuid7()->toString();
                $this->connection()->table('app.receipts')->insert([
                    'org_id' => $this->orgId(),
                    'id' => $receiptId,
                    'year' => $year,
                    'number' => $number,
                    'issued_on' => $income->date,
                    'payer_person_id' => $income->payerId ?? $income->personId,
                    'total_cents' => array_sum(array_map(static fn ($l): int => $l->amountCents, $lines)),
                    'created_by' => $this->userId(),
                ]);
                $receiptLabel = $number.'/'.$year;
            }

            $ids = [];
            foreach ($lines as $line) {
                $ids[] = $this->insert($this->incomeRow($income, $line, $method, $year, $receiptId));
            }

            if ($held) {
                foreach ($ids as $id) {
                    ReceiptHold::note($id);
                }
            }
            // Fondi: per attività di ogni riga (quella della riga o quella dell'incasso), con gli indici delle righe.
            $byActivity = [];
            foreach ($lines as $i => $line) {
                $activity = $line->activityId ?? $income->activityId;
                if ($activity !== null) {
                    $byActivity[$activity]['ids'][] = $ids[$i];
                    $byActivity[$activity]['lines'][] = $line;
                }
            }
            foreach ($byActivity as $activity => $part) {
                $this->accrueFunds($activity, $part['ids'], $part['lines'], $income->date);
            }
            $this->audit->record('ledger.income', 'app.transactions', $ids[0], [
                'lines' => count($ids),
                'cents' => array_sum(array_map(static fn ($l): int => $l->amountCents, $lines)),
                'receipt' => $receiptLabel,
            ]);

            if ($income->accountFee) {
                $this->bookCollectionFee($income->date, $year, $income->accountId, array_sum(array_map(static fn ($l): int => $l->amountCents, $lines)), $method);
            }

            return ['receipt_id' => $receiptId, 'receipt' => $receiptLabel, 'transactions' => $ids];
        });
        // Il PDF della ricevuta si fissa alla emissione (se non riesce, si fissa poi da «Verifica delle ricevute»).
        if ($result['receipt_id'] !== null) {
            Event::dispatch(new ReceiptIssued($result['receipt_id']));
        }

        return $result;
    }

    /**
     * Emette la ricevuta (una sola) per movimenti di incasso già registrati senza ricevuta (vedi ReceiptHold). I movimenti
     * già con ricevuta o annullati si saltano: ripetere la chiamata non emette una seconda ricevuta.
     *
     * @param  list<string>  $transactionIds
     * @return string|null «numero/anno», o null se non c'era niente da emettere
     */
    public function issueReceipt(array $transactionIds): ?string
    {
        $ids = array_values(array_filter($transactionIds, static fn (string $id): bool => Str::isUuid($id)));
        if ($ids === []) {
            return null;
        }
        /** @var array{id: string, label: string}|null $result */
        $result = $this->transaction(function () use ($ids): ?array {
            $rows = $this->connection()->table('app.transactions')->whereIn('id', $ids)->where('type', TxType::Income->value)
                ->whereNull('receipt_id')->whereNull('voided_at')->orderBy('tx_date')->lockForUpdate()->get(['id', 'tx_date', 'person_id', 'payer_person_id', 'amount_cents']);
            if ($rows->isEmpty()) {
                return null;
            }
            $first = $rows->first();
            $date = is_string($first->tx_date ?? null) ? $first->tx_date : now()->toDateString();
            $year = $this->years->yearFor($date);
            $number = $this->nextNumber('receipt', $year);
            $receiptId = Str::uuid7()->toString();
            $total = 0;
            foreach ($rows as $r) {
                $total += is_numeric($r->amount_cents ?? null) ? (int) $r->amount_cents : 0;
            }
            $person = is_string($first->payer_person_id ?? null) ? $first->payer_person_id : (is_string($first->person_id ?? null) ? $first->person_id : null);
            $this->connection()->table('app.receipts')->insert([
                'org_id' => $this->orgId(), 'id' => $receiptId, 'year' => $year, 'number' => $number, 'issued_on' => $date,
                'payer_person_id' => $person, 'total_cents' => $total, 'created_by' => $this->userId(),
            ]);
            $this->connection()->table('app.transactions')->whereIn('id', $rows->pluck('id')->all())->update(['receipt_id' => $receiptId]);
            $this->audit->record('ledger.receipt_issued', 'app.receipts', $receiptId, ['transactions' => $rows->count(), 'cents' => $total, 'receipt' => $number.'/'.$year]);

            return ['id' => $receiptId, 'label' => $number.'/'.$year];
        });
        if ($result === null) {
            return null;
        }
        Event::dispatch(new ReceiptIssued($result['id']));

        return $result['label'];
    }

    /**
     * La commissione di incasso del conto (quota fissa più percentuale) come spesa «costo generale» sullo stesso conto: è una
     * stima, la cifra vera la dice l'estratto conto. Senza commissione sul conto, o senza la categoria, non fa niente.
     */
    private function bookCollectionFee(string $date, int $year, string $accountId, int $totalCents, PaymentMethod $method): void
    {
        $account = Account::query()->find($accountId);
        if ($account === null) {
            return;
        }
        $fee = CollectionFee::cents($totalCents, $account->fee_fixed_cents, $account->fee_bp);
        $category = $this->categoryFor(CategoryKind::GeneralCost);
        if ($fee <= 0 || $category === null) {
            return;
        }
        $id = $this->insert([
            'tx_date' => $date,
            'fiscal_year' => $year,
            'type' => TxType::Expense->value,
            'amount_cents' => $fee,
            'account_id' => $accountId,
            'method' => $method->value,
            'category_id' => $category,
            'description' => self::text('Commissione di incasso (stima): '.$account->name, 255),
            'vat_rate' => null,
            'vat_cents' => 0,
        ]);
        $this->audit->record('ledger.collection_fee', 'app.transactions', $id, ['cents' => $fee]);
    }

    public function recordExpense(Expense $expense): string
    {
        $method = $this->checkExpense($expense, null);

        return $this->transaction(function () use ($expense, $method): string {
            $row = $this->expenseRow($expense, $method, $this->years->yearFor($expense->date));
            if ($expense->refundOf !== null) { // solo se c'è: le righe in blocco dell'import hanno tutte le stesse colonne
                $row['refund_of'] = $expense->refundOf;
            }
            $id = $this->insert($row);
            $this->audit->record('ledger.expense', 'app.transactions', $id, ['cents' => $expense->amountCents]);

            return $id;
        });
    }

    public function recordImported(array $entries, ?string $importId = null): array
    {
        $known = $this->known($entries);
        $years = [];
        $out = [];
        $rows = [];
        foreach ($entries as $i => $entry) {
            try {
                // Un anno per data, una volta sola: lo stesso controllo dell'anno chiuso di recordIncome e recordExpense.
                if ($entry instanceof Income) {
                    [$method, $lines] = $this->checkIncome($entry, $known);
                    $year = self::year($years[$entry->date] ??= $this->yearOrError($entry->date));
                    $rows[$i] = array_map(fn (IncomeLine $line): array => $this->incomeRow($entry, $line, $method, $year, null) + ['vat_reverse_charge' => false, 'vat_deductible_bp' => null, 'reversal' => false, 'import_id' => $importId], $lines);
                } else {
                    $method = $this->checkExpense($entry, $known);
                    $year = self::year($years[$entry->date] ??= $this->yearOrError($entry->date));
                    $rows[$i] = [$this->expenseRow($entry, $method, $year) + ['receipt_id' => null, 'competence_month' => null, 'import_id' => $importId]];
                }
            } catch (LedgerError $e) {
                $out[$i] = $e;
            }
        }
        if ($rows !== []) {
            $ids = [];
            $all = [];
            $who = ['org_id' => $this->orgId(), 'created_by' => $this->userId()];
            foreach ($rows as $i => $list) {
                foreach ($list as $row) {
                    $id = Str::uuid7()->toString();
                    $ids[$i][] = $id;
                    $all[] = $who + ['id' => $id] + $row;
                }
            }
            try {
                // Un solo inserimento per il blocco. Se il database ne rifiuta una (anno chiuso, conto chiuso…), il blocco
                // torna indietro e le righe si inseriscono una per una: la rifiutata dà il suo errore, le altre passano.
                $this->transaction(fn () => $this->connection()->table('app.transactions')->insert($all));
                $this->watchOverdraft(array_values(array_unique(array_filter(array_map(static fn (array $r): mixed => ($r['type'] ?? null) === TxType::Expense->value ? ($r['account_id'] ?? null) : null, $all), is_string(...)))));
                $out += $ids;
            } catch (LedgerError) {
                foreach ($rows as $i => $list) {
                    try {
                        $out[$i] = $this->transaction(fn (): array => array_map(fn (array $row): string => $this->insert($row), $list));
                    } catch (LedgerError $e) {
                        $out[$i] = $e;
                    }
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * Controlli di un incasso. Con $known (gli import) conti, voci, persone e attività si leggono dagli elenchi caricati una
     * volta per blocco; senza, dal database.
     *
     * @param  Known|null  $known
     * @return array{0: PaymentMethod, 1: list<IncomeLine>}
     */
    private function checkIncome(Income $income, ?array $known): array
    {
        if ($income->lines === []) {
            throw new LedgerError('Aggiungi almeno una riga all\'incasso.');
        }
        $method = $this->method($income->accountId, $income->method, $known);
        $this->assertPerson($income->personId, $known);
        $this->assertActivity($income->activityId, $known);

        $lines = [];
        foreach ($income->lines as $i => $line) {
            $n = $i + 1;
            $kind = $this->categoryKind($line->categoryId, $known);
            if ($kind === null || ! $kind->isIncome() || $kind === CategoryKind::Adjustment) {
                throw new LedgerError("Riga {$n}: voce non valida per un incasso.");
            }
            // Voce gratis (come il plugin): importo zero solo con uno sconto.
            if ($line->amountCents < 0 || ($line->amountCents === 0 && $line->discountCents <= 0)) {
                throw new LedgerError("Riga {$n}:importo non valido.");
            }
            if ($line->discountCents < 0 || $line->discountCents > 100_000_000_000) {
                throw new LedgerError("Riga {$n}: sconto non valido.");
            }
            if ($line->competenceMonth !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $line->competenceMonth) !== 1) {
                throw new LedgerError("Riga {$n}:mese di competenza non valido.");
            }
            if ($line->vatRate !== null && ! Vat::isRate($line->vatRate)) {
                throw new LedgerError("Riga {$n}:aliquota IVA non valida.");
            }
            $this->assertVat($line->vatRate, "Riga {$n}:");
            $this->assertPerson($line->personId, $known);
            $this->assertActivity($line->activityId, $known);
            $lines[] = $line;
        }

        return [$method, $lines];
    }

    /** @param  Known|null  $known  come in checkIncome() */
    private function checkExpense(Expense $expense, ?array $known): PaymentMethod
    {
        $method = $this->method($expense->accountId, $expense->method, $known);
        $kind = $this->categoryKind($expense->categoryId, $known);
        // Lo storno di un incasso sta sulla voce d'entrata dell'incasso; ogni altra spesa su una voce d'uscita.
        if ($expense->reversal && ($kind === null || ! $kind->takesReversal())) {
            throw new LedgerError('Lo storno di un incasso va sulla voce d\'entrata dell\'incasso.');
        }
        if (! $expense->reversal && ($kind === null || ! $kind->isExpense() || $kind === CategoryKind::Adjustment)) {
            throw new LedgerError('Voce non valida per una spesa.');
        }
        if ($expense->amountCents <= 0) {
            throw new LedgerError('Importo non valido.');
        }
        if ($expense->vatRate !== null && ! Vat::isRate($expense->vatRate)) {
            throw new LedgerError('Aliquota IVA non valida.');
        }
        $this->assertVat($expense->vatRate, '');
        if ($expense->reverseCharge && ($expense->vatRate !== null || ! $this->fiscal->hasVat())) {
            throw new LedgerError($this->fiscal->hasVat() ? 'Il reverse charge non ha un\'aliquota: scegli o l\'aliquota o il reverse charge.' : 'Senza partita IVA non si può applicare l\'IVA.');
        }
        if ($expense->vatDeductibleBp !== null && ($expense->vatRate === null || $expense->reversal || $expense->vatDeductibleBp < 0 || $expense->vatDeductibleBp > 10000)) {
            throw new LedgerError($expense->vatRate === null ? 'La percentuale di IVA detraibile serve solo per una spesa con l\'aliquota.' : 'La percentuale di IVA detraibile deve stare tra 0% e 100%.');
        }
        $this->assertPerson($expense->personId, $known);
        $this->assertActivity($expense->activityId, $known);

        return $method;
    }

    /** @return array<string, mixed> */
    private function incomeRow(Income $income, IncomeLine $line, PaymentMethod $method, int $year, ?string $receiptId): array
    {
        return [
            'tx_date' => $income->date,
            'fiscal_year' => $year,
            'type' => TxType::Income->value,
            'amount_cents' => $line->amountCents,
            'account_id' => $income->accountId,
            'method' => $method->value,
            'category_id' => $line->categoryId,
            'person_id' => $line->personId ?? $income->personId,
            'activity_id' => $line->activityId ?? $income->activityId,
            'receipt_id' => $receiptId,
            'competence_month' => $line->competenceMonth,
            'description' => self::text(self::withDiscount($line), 255),
            'document_ref' => $income->documentRef === null ? null : self::text($income->documentRef, 80),
            'vat_rate' => $line->vatRate,
            'vat_cents' => $line->vatRate === null ? 0 : Vat::split($line->amountCents, $line->vatRate, true)['vat'],
        ]
            // Chi paga per un'altra persona: la colonna c'è solo quando serve, così le righe importate insieme restano uguali.
            // Con la persona sulla riga, chi paga è quello dell'incasso.
            + (($payer = $income->payerId ?? ($line->personId !== null ? $income->personId : null)) !== null && $payer !== ($line->personId ?? $income->personId) ? ['payer_person_id' => $payer] : [])
            + ($line->discountCents > 0 ? ['discount_cents' => $line->discountCents] : []);
    }

    /** La descrizione con lo sconto e il suo motivo, come il plugin: «Corso · sconto 10,00 € (open day)». */
    private static function withDiscount(IncomeLine $line): string
    {
        if ($line->discountCents <= 0) {
            return $line->description;
        }
        $note = trim($line->discountNote);
        $text = 'sconto '.Money::format($line->discountCents).($note !== '' ? ' ('.$note.')' : '');

        return trim($line->description) === '' ? ucfirst($text) : trim($line->description).' · '.$text;
    }

    /** @return array<string, mixed> */
    private function expenseRow(Expense $expense, PaymentMethod $method, int $year): array
    {
        return [
            'tx_date' => $expense->date,
            'fiscal_year' => $year,
            'type' => TxType::Expense->value,
            'amount_cents' => $expense->amountCents,
            'account_id' => $expense->accountId,
            'method' => $method->value,
            'category_id' => $expense->categoryId,
            'person_id' => $expense->personId,
            'activity_id' => $expense->activityId,
            'description' => self::text($expense->reversal && ! str_starts_with($expense->description, self::REVERSAL_PREFIX) ? self::REVERSAL_PREFIX.$expense->description : $expense->description, 255),
            'reversal' => $expense->reversal,
            'document_ref' => $expense->documentRef === null ? null : self::text($expense->documentRef, 80),
            'vat_rate' => $expense->vatRate,
            'vat_cents' => $expense->vatRate === null ? 0 : Vat::split($expense->amountCents, $expense->vatRate, true)['vat'],
            'vat_reverse_charge' => $expense->reverseCharge,
            'vat_deductible_bp' => $expense->vatRate === null ? null : $expense->vatDeductibleBp,
        ];
    }

    private function yearOrError(string $date): int|LedgerError
    {
        try {
            return $this->transaction(fn (): int => $this->years->yearFor($date));
        } catch (LedgerError $e) {
            return $e;
        }
    }

    private static function year(int|LedgerError $year): int
    {
        return $year instanceof LedgerError ? throw $year : $year;
    }

    /**
     * Conti, voci, persone e attività citati dalle voci, in una query per tipo.
     *
     * @param  list<Income|Expense>  $entries
     * @return Known
     */
    private function known(array $entries): array
    {
        $ids = ['accounts' => [], 'categories' => [], 'people' => [], 'activities' => []];
        foreach ($entries as $e) {
            $ids['accounts'][] = $e->accountId;
            $ids['people'][] = $e->personId;
            $ids['activities'][] = $e->activityId;
            foreach ($e instanceof Income ? array_map(static fn (IncomeLine $l): string => $l->categoryId, $e->lines) : [$e->categoryId] as $c) {
                $ids['categories'][] = $c;
            }
        }
        $ids = array_map(static fn (array $list): array => array_values(array_unique(array_filter($list, static fn (?string $id): bool => $id !== null && Str::isUuid($id)))), $ids);
        $c = $this->connection();
        $known = ['accounts' => [], 'categories' => [], 'people' => [], 'activities' => []];
        foreach ($ids['accounts'] === [] ? [] : $c->table('app.accounts')->whereIn('id', $ids['accounts'])->get(['id', 'type', 'closed_at']) as $a) {
            if (is_string($a->id ?? null)) {
                $known['accounts'][$a->id] = ['type' => is_string($a->type ?? null) ? $a->type : 'other', 'closed' => ($a->closed_at ?? null) !== null];
            }
        }
        foreach ($ids['categories'] === [] ? [] : $c->table('app.categories')->whereIn('id', $ids['categories'])->whereNull('deleted_at')->get(['id', 'kind']) as $r) {
            if (is_string($r->id ?? null) && is_string($r->kind ?? null)) {
                $known['categories'][$r->id] = $r->kind;
            }
        }
        foreach ($ids['people'] === [] ? [] : $c->table('app.people')->whereIn('id', $ids['people'])->whereNull('deleted_at')->pluck('id') as $id) {
            if (is_string($id)) {
                $known['people'][$id] = true;
            }
        }
        foreach ($ids['activities'] === [] ? [] : $c->table('app.activities')->whereIn('id', $ids['activities'])->pluck('id') as $id) {
            if (is_string($id)) {
                $known['activities'][$id] = true;
            }
        }

        return $known;
    }

    public function replacementProblem(string $receiptId): string
    {
        $receipt = Str::isUuid($receiptId) ? $this->connection()->table('app.receipts')->where('id', $receiptId)->first(['voided_at']) : null;
        if ($receipt === null || ($receipt->voided_at ?? null) === null) {
            return 'Questa ricevuta non è annullata: non serve una sostitutiva.';
        }
        $have = $this->connection()->table('app.receipts')->where('replaces_id', $receiptId)->first(['number', 'year']);
        if ($have !== null) {
            return 'Esiste già la ricevuta sostitutiva n. '.self::scalarText($have->number ?? '').'/'.self::scalarText($have->year ?? '').'.';
        }
        $years = $this->connection()->table('app.transactions')->where('receipt_id', $receiptId)->whereNull('voided_at')->distinct()->pluck('fiscal_year')->all();
        if ($years === []) {
            return 'Non restano voci incassate: non c\'è nessuna ricevuta sostitutiva da emettere.';
        }
        $today = now('Europe/Rome')->toDateString();
        $closed = $this->connection()->table('app.fiscal_years')->where('status', '<>', 'open')
            ->where(static fn (Builder $q): Builder => $q->whereIn('year', $years)->orWhere(static fn (Builder $w): Builder => $w->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)))
            ->orderBy('year')->value('year');

        return $closed !== null ? 'Ricevuta sostitutiva non emessa: l\'anno fiscale '.self::scalarText($closed).' è chiuso.' : '';
    }

    public function issueReplacementReceipt(string $receiptId): string
    {
        /** @var array{id: string, label: string} $result */
        $result = $this->transaction(function () use ($receiptId): array {
            $problem = $this->replacementProblem($receiptId);
            if ($problem !== '') {
                throw new LedgerError($problem);
            }
            // Niente blocco sulla ricevuta (l'app non ha UPDATE su receipts): due sostitutive della stessa le ferma l'indice unico su replaces_id.
            $old = $this->connection()->table('app.receipts')->where('id', $receiptId)->first(['number', 'year', 'payer_person_id']);
            $rows = $this->connection()->table('app.transactions')->where('receipt_id', $receiptId)->whereNull('voided_at')->lockForUpdate()->get(['id', 'amount_cents']);
            if ($old === null || $rows->isEmpty()) {
                throw new LedgerError('Non restano voci incassate: non c\'è nessuna ricevuta sostitutiva da emettere.');
            }
            $today = now('Europe/Rome')->toDateString();
            $year = $this->years->yearFor($today);
            $number = $this->nextNumber('receipt', $year);
            $id = Str::uuid7()->toString();
            $total = (int) $rows->sum(static fn (object $r): int => is_numeric($r->amount_cents ?? null) ? (int) $r->amount_cents : 0);
            $this->connection()->table('app.receipts')->insert([
                'org_id' => $this->orgId(), 'id' => $id, 'year' => $year, 'number' => $number, 'issued_on' => $today,
                'payer_person_id' => is_string($old->payer_person_id ?? null) ? $old->payer_person_id : null, 'total_cents' => $total,
                'replaces_id' => $receiptId, 'created_by' => $this->userId(),
            ]);
            $this->connection()->table('app.transactions')->whereIn('id', $rows->pluck('id')->all())->update(['receipt_id' => $id]);
            $replaces = self::scalarText($old->number ?? '').'/'.self::scalarText($old->year ?? '');
            $this->audit->record('ledger.receipt_replaced', 'app.receipts', $id, ['receipt' => $number.'/'.$year, 'replaces' => $replaces, 'transactions' => $rows->count()]);

            return ['id' => $id, 'label' => $number.'/'.$year];
        });
        Event::dispatch(new ReceiptIssued($result['id']));

        return $result['label'];
    }

    private static function scalarText(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    public function recordTransfer(string $date, string $fromAccountId, string $toAccountId, int $cents, string $description = '', ?string $importId = null): string
    {
        if ($fromAccountId === $toAccountId) {
            throw new LedgerError('Scegli due conti diversi.');
        }
        if ($cents <= 0) {
            throw new LedgerError('Importo non valido.');
        }
        $out = $this->method($fromAccountId, null);
        $in = $this->method($toAccountId, null);
        $category = $this->connection()->table('app.categories')->where('kind', CategoryKind::Adjustment->value)->whereNull('deleted_at')->value('id');
        if (! is_string($category)) {
            throw new LedgerError('Manca la voce «Rettifica di cassa», usata per i giroconti.');
        }

        return $this->transaction(function () use ($date, $fromAccountId, $toAccountId, $cents, $description, $out, $in, $category, $importId): string {
            $year = $this->years->yearFor($date);
            $transfer = Str::uuid7()->toString();
            foreach ([[TxType::TransferOut, $fromAccountId, $out], [TxType::TransferIn, $toAccountId, $in]] as [$type, $account, $method]) {
                $this->insert([
                    'tx_date' => $date,
                    'fiscal_year' => $year,
                    'type' => $type->value,
                    'amount_cents' => $cents,
                    'account_id' => $account,
                    'method' => $method->value,
                    'category_id' => $category,
                    'transfer_id' => $transfer,
                    'description' => self::text($description, 255),
                ] + ($importId !== null ? ['import_id' => $importId] : []));
            }
            $this->audit->record('ledger.transfer', 'app.transactions', null, ['cents' => $cents]);

            return $transfer;
        });
    }

    public function recordCashCount(string $accountId, string $date, int $countedCents, bool $adjust, ?string $notes = null): int
    {
        $account = Str::isUuid($accountId) ? $this->connection()->table('app.accounts')->where('id', $accountId)->first(['type', 'closed_at']) : null;
        if ($account === null) {
            throw new LedgerError('Conto non valido.');
        }
        if (($account->closed_at ?? null) !== null) {
            throw new LedgerError('Il conto è chiuso: riaprilo per registrare movimenti.');
        }
        $category = $this->connection()->table('app.categories')->where('kind', CategoryKind::Adjustment->value)->whereNull('deleted_at')->value('id');
        if (! is_string($category)) {
            throw new LedgerError('Manca la voce «Rettifica di cassa».');
        }

        return $this->transaction(function () use ($accountId, $date, $countedCents, $adjust, $notes, $account, $category): int {
            $expected = $this->balanceAt($accountId, $date);
            $diff = $countedCents - $expected;
            $adjustment = null;
            if ($adjust && $diff !== 0) {
                $adjustment = $this->insert([
                    'tx_date' => $date,
                    'fiscal_year' => $this->years->yearFor($date),
                    'type' => $diff > 0 ? TxType::Income->value : TxType::Expense->value,
                    'amount_cents' => abs($diff),
                    'account_id' => $accountId,
                    'method' => ($account->type ?? '') === 'cash' ? PaymentMethod::Cash->value : PaymentMethod::Other->value,
                    'category_id' => $category,
                    'description' => 'Rettifica da verifica saldo',
                ]);
            }
            $this->connection()->table('app.cash_counts')->insert([
                'org_id' => $this->orgId(), 'id' => Str::uuid7()->toString(), 'account_id' => $accountId, 'count_date' => $date,
                'counted_cents' => $countedCents, 'expected_cents' => $expected, 'difference_cents' => $diff, 'adjustment_tx_id' => $adjustment,
                'notes' => $notes === null || trim($notes) === '' ? null : self::text($notes, 255), 'created_by' => $this->userId(),
            ]);
            $this->audit->record('ledger.cash_count', 'app.accounts', $accountId, ['difference' => $diff, 'adjusted' => $adjustment !== null]);

            return $diff;
        });
    }

    /** Il saldo del conto alla fine del giorno: partenza più i movimenti non stornati fino a quella data. */
    private function balanceAt(string $accountId, string $date): int
    {
        $v = $this->connection()->scalar(<<<'SQL'
            SELECT a.opening_cents + COALESCE((SELECT sum(CASE WHEN t.type IN ('income', 'transfer_in') THEN t.amount_cents ELSE -t.amount_cents END)
                FROM app.transactions t WHERE t.account_id = a.id AND t.voided_at IS NULL AND t.tx_date <= ?::date), 0)
            FROM app.accounts a WHERE a.id = ?::uuid
        SQL, [$date, $accountId]);

        return is_numeric($v) ? (int) $v : 0;
    }

    public function void(string $transactionId, string $reason): int
    {
        if (! Str::isUuid($transactionId)) {
            throw new LedgerError('Movimento non trovato.');
        }

        return $this->transaction(function () use ($transactionId, $reason): int {
            $this->watchOverdraft(array_values(array_filter($this->connection()->table('app.transactions')->where('id', $transactionId)->orWhere('transfer_id', $transactionId)->pluck('account_id')->all(), is_string(...))));
            $count = $this->connection()->scalar('SELECT app.void_transaction(?, ?, ?)', [$transactionId, $reason, $this->userId()]);
            $this->audit->record('ledger.voided', 'app.transactions', $transactionId, ['rows' => is_numeric($count) ? (int) $count : 0]);
            // Nella stessa transazione: chi ha dati legati al movimento (i rimborsi ai volontari pagati) li riallinea.
            Event::dispatch(new TransactionVoided($transactionId));

            return is_numeric($count) ? (int) $count : 0;
        });
    }

    public function assignActivity(string $transactionId, ?string $activityId): void
    {
        $this->assertActivity($activityId);
        $this->transaction(function () use ($transactionId, $activityId): void {
            $tx = Str::isUuid($transactionId)
                ? $this->connection()->table('app.transactions')->where('id', $transactionId)->whereNull('voided_at')->lockForUpdate()->first(['id', 'type', 'activity_id'])
                : null;
            if ($tx === null) {
                throw new LedgerError('Movimento non trovato o già annullato.');
            }
            if (! in_array($tx->type ?? null, [TxType::Income->value, TxType::Expense->value], true)) {
                throw new LedgerError('Un giroconto non si assegna a un\'attività.');
            }
            if (($tx->activity_id ?? null) === $activityId) {
                return;
            }
            $this->connection()->table('app.transactions')->where('id', $transactionId)->update(['activity_id' => $activityId]);
            $from = $tx->activity_id ?? null;
            $this->audit->record('ledger.activity', 'app.transactions', $transactionId, ['from' => is_string($from) ? $from : null, 'to' => $activityId]);
        });
    }

    public function reassignIncomePerson(array $transactionIds, string $toPersonId, string $note): void
    {
        $ids = array_values(array_unique($transactionIds));
        if ($ids === []) {
            return;
        }
        $this->assertPerson($toPersonId);
        if (trim($note) === '') {
            throw new LedgerError('Manca la nota sul cambio di persona.');
        }
        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw new LedgerError('Movimento non trovato.');
            }
        }
        $this->transaction(function () use ($ids, $toPersonId, $note): void {
            $from = [];
            $receipts = [];
            foreach ($this->connection()->table('app.transactions')->whereIn('id', $ids)->where('type', TxType::Income->value)->whereNull('voided_at')
                ->orderBy('id')->lockForUpdate()->get(['id', 'person_id', 'receipt_id']) as $r) {
                if (is_string($r->id ?? null) && ($r->person_id ?? null) !== $toPersonId) {
                    $from[$r->id] = is_string($r->person_id ?? null) ? $r->person_id : null;
                    if (is_string($r->receipt_id ?? null)) {
                        $receipts[$r->receipt_id] = true;
                    }
                }
            }
            if ($from === []) {
                return;
            }
            // Una ricevuta il cui PDF non è ancora fissato si fissa adesso, con i dati di prima della cessione.
            foreach (array_keys($receipts) as $receiptId) {
                app(ReceiptFiles::class)->fix($receiptId, 'lotto');
            }
            $this->connection()->scalar('SELECT app.reassign_income_person(?::uuid[], ?::uuid, ?)', ['{'.implode(',', array_keys($from)).'}', $toPersonId, $note]);
            foreach ($from as $id => $personId) {
                $this->audit->record('ledger.person', 'app.transactions', $id, ['from' => $personId, 'to' => $toPersonId]);
            }
        });
    }

    public function activityTotals(array $activityIds): array
    {
        if ($activityIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->connection()->table('app.transactions')->whereIn('activity_id', $activityIds)->whereNull('voided_at')
            ->groupBy('activity_id')
            // Gli storni si sottraggono dagli incassi e non sono spese (incasso netto).
            ->selectRaw("activity_id, coalesce(sum(amount_cents) FILTER (WHERE type = 'income'), 0) - coalesce(sum(amount_cents) FILTER (WHERE reversal), 0) AS income, coalesce(sum(amount_cents) FILTER (WHERE type = 'expense' AND NOT reversal), 0) AS expense")
            ->get();
        foreach ($rows as $r) {
            if (is_string($r->activity_id ?? null)) {
                $out[$r->activity_id] = ['income' => is_numeric($r->income ?? null) ? (int) $r->income : 0, 'expense' => is_numeric($r->expense ?? null) ? (int) $r->expense : 0];
            }
        }

        return $out;
    }

    public function fiscalYearOf(string $date): int
    {
        return $this->years->peek($date);
    }

    public function activityTotalsByFiscalYear(array $activityIds): array
    {
        if ($activityIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->connection()->table('app.transactions as t')->join('app.fiscal_years as f', static fn (JoinClause $j) => $j->on('f.org_id', '=', 't.org_id')->on('f.year', '=', 't.fiscal_year'))
            ->whereIn('t.activity_id', $activityIds)->whereNull('t.voided_at')->groupBy('f.year', 'f.starts_on', 'f.ends_on')->orderBy('f.starts_on')
            ->selectRaw("f.year, f.starts_on, f.ends_on, coalesce(sum(t.amount_cents) FILTER (WHERE t.type = 'income'), 0) - coalesce(sum(t.amount_cents) FILTER (WHERE t.reversal), 0) AS income, coalesce(sum(t.amount_cents) FILTER (WHERE t.type = 'expense' AND NOT t.reversal), 0) AS expense")
            ->get();
        foreach ($rows as $r) {
            $out[] = [
                'year' => is_numeric($r->year ?? null) ? (int) $r->year : 0,
                'starts_on' => is_string($r->starts_on ?? null) ? $r->starts_on : '',
                'ends_on' => is_string($r->ends_on ?? null) ? $r->ends_on : '',
                'income' => is_numeric($r->income ?? null) ? (int) $r->income : 0,
                'expense' => is_numeric($r->expense ?? null) ? (int) $r->expense : 0,
            ];
        }

        return $out;
    }

    public function activityMovements(string $activityId): array
    {
        $rows = $this->connection()->table('app.transactions as t')
            ->join('app.categories as c', 'c.id', '=', 't.category_id')
            ->leftJoin('app.receipts as r', 'r.id', '=', 't.receipt_id')
            ->where('t.activity_id', $activityId)
            ->orderByDesc('t.tx_date')->orderByDesc('t.created_at')->orderByDesc('t.id')
            ->limit(500)
            ->get(['t.id', 't.tx_date', 't.type', 't.amount_cents', 'c.name as category', 't.person_id', 't.description', 't.voided_at', 't.receipt_id', 'r.number', 'r.year', 't.reversal']);

        return array_values($rows->map(static fn (object $r): array => [
            'id' => is_string($r->id ?? null) ? $r->id : '',
            'date' => is_string($r->tx_date ?? null) ? $r->tx_date : '',
            'type' => is_string($r->type ?? null) ? $r->type : '',
            'cents' => is_numeric($r->amount_cents ?? null) ? (int) $r->amount_cents : 0,
            'category' => is_string($r->category ?? null) ? $r->category : '',
            'person_id' => is_string($r->person_id ?? null) ? $r->person_id : null,
            'description' => is_string($r->description ?? null) ? $r->description : '',
            'receipt' => is_numeric($r->number ?? null) && is_numeric($r->year ?? null) ? $r->number.'/'.$r->year : null,
            'receipt_id' => is_string($r->receipt_id ?? null) ? $r->receipt_id : null,
            'voided' => ($r->voided_at ?? null) !== null,
            'reversal' => in_array($r->reversal ?? false, [true, 1, 't', '1'], true), // storno dell'entrata: uscita sulla voce d'entrata
        ])->all());
    }

    public function activityIncomes(string $activityId, ?string $personId = null, ?array $transactionIds = null): array
    {
        $q = $this->connection()->table('app.transactions as t')->where('t.activity_id', $activityId)->where('t.type', TxType::Income->value)->whereNull('t.voided_at');
        if ($personId !== null) {
            $q->where('t.person_id', $personId);
        }
        if ($transactionIds !== null) {
            $q->whereIn('t.id', $transactionIds);
        }
        $refunded = $this->connection()->table('app.transactions as r')->whereColumn('r.refund_of', 't.id')->whereNull('r.voided_at')->selectRaw('coalesce(sum(r.amount_cents), 0)');
        $out = [];
        foreach ($q->orderBy('t.tx_date')->orderBy('t.id')->select(['t.id', 't.tx_date', 't.fiscal_year', 't.amount_cents', 't.person_id', 't.payer_person_id', 't.competence_month', 't.account_id', 't.method', 't.vat_rate', 't.receipt_id'])
            ->selectSub($refunded, 'refunded')->get() as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): ?string => is_string($v[$k] ?? null) ? $v[$k] : null;
            $i = static fn (string $k): int => is_numeric($v[$k] ?? null) ? (int) $v[$k] : 0;
            $out[] = ['id' => (string) $s('id'), 'date' => substr((string) $s('tx_date'), 0, 10), 'fiscal_year' => $i('fiscal_year'), 'cents' => $i('amount_cents'), 'refunded' => $i('refunded'),
                'person_id' => $s('person_id'), 'payer_id' => $s('payer_person_id'), 'month' => $s('competence_month'), 'account_id' => (string) $s('account_id'), 'method' => (string) $s('method'),
                'vat_rate' => is_numeric($v['vat_rate'] ?? null) ? (int) $v['vat_rate'] : null, 'receipt_id' => $s('receipt_id')];
        }

        return $out;
    }

    public function personRows(string $personId, int $limit = 15): array
    {
        if (! Str::isUuid($personId)) {
            return [];
        }
        $out = [];
        foreach ($this->connection()->table('app.transactions as t')->join('app.categories as c', 'c.id', '=', 't.category_id')->leftJoin('app.activities as a', 'a.id', '=', 't.activity_id')
            ->where('t.person_id', $personId)->whereNull('t.voided_at')->orderByDesc('t.tx_date')->orderByDesc('t.id')->limit(max(1, min($limit, 100)))
            ->get(['t.id', 't.tx_date', 't.type', 'c.name as category', 't.activity_id', 'a.name as activity', 't.amount_cents']) as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): ?string => is_string($v[$k] ?? null) ? $v[$k] : null;
            $out[] = ['id' => (string) $s('id'), 'date' => substr((string) $s('tx_date'), 0, 10), 'type' => (string) $s('type'), 'category' => (string) $s('category'),
                'activity_id' => $s('activity_id'), 'activity' => $s('activity'), 'cents' => is_numeric($v['amount_cents'] ?? null) ? (int) $v['amount_cents'] : 0];
        }

        return $out;
    }

    public function activityExpenses(string $activityId): array
    {
        $out = [];
        foreach ($this->connection()->table('app.transactions')->where('activity_id', $activityId)->where('type', TxType::Expense->value)->whereNull('voided_at')
            ->orderBy('tx_date')->get(['id', 'fiscal_year', 'amount_cents', 'refund_of', 'reversal']) as $r) {
            $v = get_object_vars($r);
            $out[] = ['id' => is_string($v['id'] ?? null) ? $v['id'] : '', 'fiscal_year' => is_numeric($v['fiscal_year'] ?? null) ? (int) $v['fiscal_year'] : 0,
                'cents' => is_numeric($v['amount_cents'] ?? null) ? (int) $v['amount_cents'] : 0, 'refund_of' => is_string($v['refund_of'] ?? null) ? $v['refund_of'] : null,
                'reversal' => in_array($v['reversal'] ?? false, [true, 1, 't', '1'], true)];
        }

        return $out;
    }

    public function receiptTransactions(string $receiptId): array
    {
        return array_values(array_filter($this->connection()->table('app.transactions')->where('receipt_id', $receiptId)->whereNull('voided_at')->pluck('id')->all(), is_string(...)));
    }

    /**
     * La parte di ogni riga di un incasso dell'attività che va nel fondo del referente (passo E2), nella stessa operazione.
     * Con i fondi spenti, o senza regola, non scrive niente.
     *
     * @param  list<string>  $ids
     * @param  list<IncomeLine>  $lines
     */
    private function accrueFunds(string $activityId, array $ids, array $lines, string $date): void
    {
        $funds = app(FundService::class);
        if (! $funds->enabled() || ! app()->bound(FundRules::class)) {
            return;
        }
        $rule = app(FundRules::class)->ruleFor($activityId);
        if ($rule === null) {
            return;
        }
        foreach ($lines as $i => $line) {
            $cents = FundShare::cents($rule['mode'], $rule['value'], $line->amountCents);
            if ($cents > 0 && isset($ids[$i])) {
                $funds->shareToFund($funds->openFor($activityId, $rule['name'], $rule['person_id']), $cents, $funds->shareDate($date, $line->competenceMonth), $ids[$i], 'Parte del pagamento');
            }
        }
    }

    public function activityPayments(string $activityId): array
    {
        $out = [];
        $rows = $this->connection()->table('app.transactions')->where('activity_id', $activityId)->where('type', TxType::Income->value)
            ->whereNull('voided_at')->whereNotNull('person_id')
            ->groupByRaw("person_id, coalesce(competence_month, to_char(tx_date, 'YYYY-MM'))")
            ->selectRaw("person_id, coalesce(competence_month, to_char(tx_date, 'YYYY-MM')) AS ym, sum(amount_cents) AS cents")
            ->get();
        foreach ($rows as $r) {
            if (is_string($r->person_id ?? null) && is_string($r->ym ?? null)) {
                $out[$r->person_id][$r->ym] = is_numeric($r->cents ?? null) ? (int) $r->cents : 0;
            }
        }

        return $out;
    }

    public function liveAmounts(array $transactionIds): array
    {
        $out = [];
        if ($transactionIds === []) {
            return $out;
        }
        foreach ($this->connection()->table('app.transactions')->whereIn('id', $transactionIds)->whereNull('voided_at')->get(['id', 'amount_cents']) as $row) {
            if (is_string($row->id ?? null) && is_numeric($row->amount_cents ?? null)) {
                $out[$row->id] = (int) $row->amount_cents;
            }
        }

        return $out;
    }

    public function settledAmounts(array $transactionIds): array
    {
        $out = [];
        if ($transactionIds === []) {
            return $out;
        }
        foreach ($this->connection()->table('app.transactions')->whereIn('id', $transactionIds)->whereNull('voided_at')->get(['id', 'amount_cents', 'discount_cents']) as $row) {
            if (is_string($row->id ?? null) && is_numeric($row->amount_cents ?? null)) {
                $out[$row->id] = (int) $row->amount_cents + (is_numeric($row->discount_cents ?? null) ? (int) $row->discount_cents : 0);
            }
        }

        return $out;
    }

    public function incomeCategories(): array
    {
        $kinds = array_map(static fn (CategoryKind $k): string => $k->value,
            array_values(array_filter(CategoryKind::cases(), static fn (CategoryKind $k): bool => $k->isIncome() && $k !== CategoryKind::Adjustment)));
        $out = [];
        foreach ($this->connection()->table('app.categories')->whereIn('kind', $kinds)->whereNull('deleted_at')->orderBy('sort_order')->get(['id', 'name']) as $row) {
            if (is_string($row->id ?? null) && is_string($row->name ?? null)) {
                $out[] = ['id' => $row->id, 'name' => $row->name];
            }
        }

        return $out;
    }

    public function cashAccounts(): array
    {
        $out = [];
        $rows = $this->connection()->table('app.accounts')->whereNull('closed_at')->whereIn('type', [AccountType::Cash->value, AccountType::Pos->value])
            ->orderByRaw('CASE WHEN type = ? THEN 0 ELSE 1 END', [AccountType::Cash->value])->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'type']);
        foreach ($rows as $row) {
            if (is_string($row->id ?? null) && is_string($row->name ?? null)) {
                $out[] = ['id' => $row->id, 'name' => $row->name, 'kind' => ($row->type ?? null) === AccountType::Cash->value ? 'cash' : 'pos'];
            }
        }

        return $out;
    }

    public function balances(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.account_balances')->get(['account_id', 'balance_cents']) as $row) {
            if (is_string($row->account_id ?? null) && is_numeric($row->balance_cents ?? null)) {
                $out[$row->account_id] = (int) $row->balance_cents;
            }
        }

        return $out;
    }

    public function namedCategory(string $name, CategoryKind $kind): string
    {
        $id = $this->connection()->table('app.categories')->where('kind', $kind->value)->where('name', $name)->whereNull('deleted_at')->value('id');
        if (is_string($id)) {
            return $id;
        }
        $group = $this->connection()->table('app.categories')->where('kind', $kind->value)->whereNull('deleted_at')->orderBy('sort_order')->value('fiscal_group');
        $order = $this->connection()->table('app.categories')->max('sort_order');
        $category = new Category(['name' => $name, 'kind' => $kind, 'fiscal_group' => is_string($group) ? $group : null, 'sort_order' => is_numeric($order) ? (int) $order + 1 : 0]);
        $category->save();

        return $category->id;
    }

    public function categoryFor(CategoryKind $kind): ?string
    {
        $id = $this->connection()->table('app.categories')->where('kind', $kind->value)->whereNull('deleted_at')
            ->orderBy('sort_order')->value('id');

        return is_string($id) ? $id : null;
    }

    public function reversalCategory(string $incomeId): string
    {
        $id = Str::isUuid($incomeId) ? $this->connection()->table('app.transactions as t')->join('app.categories as c', 'c.id', '=', 't.category_id')
            ->where('t.id', $incomeId)->where('t.type', TxType::Income->value)->whereNull('c.deleted_at')->whereIn('c.kind', self::reversalKinds())
            ->value('c.id') : null;

        return is_string($id) ? $id : $this->activityFeeCategory();
    }

    public function reversalCategoryFor(string $activityId, ?string $personId, ?string $month = null): string
    {
        if ($personId === null || ! Str::isUuid($personId) || ! Str::isUuid($activityId)) {
            return $this->activityFeeCategory();
        }
        // L'ultimo incasso della persona per il corso: prima nel mese, poi in generale.
        foreach ($month !== null ? [$month, null] : [null] as $m) {
            $id = $this->connection()->table('app.transactions as t')->join('app.categories as c', 'c.id', '=', 't.category_id')
                ->where('t.activity_id', $activityId)->where('t.person_id', $personId)->where('t.type', TxType::Income->value)->whereNull('t.voided_at')
                ->whereNull('c.deleted_at')->whereIn('c.kind', self::reversalKinds())
                ->when($m !== null, static fn (Builder $q) => $q->whereRaw("coalesce(t.competence_month, to_char(t.tx_date, 'YYYY-MM')) = ?", [$m]))
                ->orderByDesc('t.tx_date')->orderByDesc('t.created_at')->orderByDesc('t.id')->value('c.id');
            if (is_string($id)) {
                return $id;
            }
        }

        return $this->activityFeeCategory();
    }

    /** «Contributo attività / corso»: la prima voce di quella natura, creata se manca. */
    private function activityFeeCategory(): string
    {
        return $this->categoryFor(CategoryKind::ActivityFee) ?? $this->namedCategory(CategoryKind::ActivityFee->label(), CategoryKind::ActivityFee);
    }

    /** @return list<string> le nature delle voci su cui può stare uno storno */
    private static function reversalKinds(): array
    {
        return array_values(array_map(static fn (CategoryKind $k): string => $k->value, array_filter(CategoryKind::cases(), static fn (CategoryKind $k): bool => $k->takesReversal())));
    }

    public function openAccounts(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.accounts')->whereNull('closed_at')->orderBy('sort_order')->orderBy('name')->get(['id', 'name']) as $row) {
            if (is_string($row->id ?? null) && is_string($row->name ?? null)) {
                $out[] = ['id' => $row->id, 'name' => $row->name];
            }
        }

        return $out;
    }

    /**
     * Saldo ricalcolato da zero dalla prima nota (per le verifiche: deve coincidere con balances()).
     *
     * @return array<string, int>
     */
    public function recomputedBalances(): array
    {
        $rows = $this->connection()->select(<<<'SQL'
            SELECT a.id, a.opening_cents + coalesce(sum(CASE WHEN t.type IN ('income', 'transfer_in') THEN t.amount_cents ELSE -t.amount_cents END)
                   FILTER (WHERE t.voided_at IS NULL), 0) AS balance
            FROM app.accounts a LEFT JOIN app.transactions t ON t.org_id = a.org_id AND t.account_id = a.id
            GROUP BY a.id, a.opening_cents
        SQL);

        $out = [];
        foreach ($rows as $row) {
            if (is_object($row) && is_string($row->id ?? null) && is_numeric($row->balance ?? null)) {
                $out[$row->id] = (int) $row->balance;
            }
        }

        return $out;
    }

    /** Numero successivo senza buchi: la riga del contatore resta bloccata fino alla fine della transazione. */
    private function nextNumber(string $kind, int $year): int
    {
        $c = $this->connection();
        $c->table('app.counters')->insertOrIgnore(['org_id' => $this->orgId(), 'kind' => $kind, 'year' => $year, 'last_value' => 0]);
        $last = $c->table('app.counters')->where('kind', $kind)->where('year', $year)->lockForUpdate()->value('last_value');
        $next = (is_numeric($last) ? (int) $last : 0) + 1;
        $c->table('app.counters')->where('kind', $kind)->where('year', $year)->update(['last_value' => $next]);

        return $next;
    }

    /**
     * Uscite, giroconti in uscita e annullamenti: a transazione chiusa, i conti toccati che sono sotto zero finiscono
     * nell'avviso (OverdraftNotices). Non blocca nulla (decisione del titolare, 1/12/2026).
     *
     * @param  list<string>  $accountIds
     */
    private function watchOverdraft(array $accountIds): void
    {
        if ($accountIds === []) {
            return;
        }
        $connection = $this->connection();
        $check = function () use ($connection, $accountIds): void {
            $rows = $connection->table('app.account_balances as b')->join('app.accounts as a', 'a.id', '=', 'b.account_id')
                ->whereIn('b.account_id', $accountIds)->where('b.balance_cents', '<', 0)->get(['a.name', 'b.balance_cents']);
            foreach ($rows as $row) {
                if (is_string($row->name) && is_numeric($row->balance_cents)) {
                    $this->overdraft->add($row->name, (int) $row->balance_cents);
                }
            }
        };
        if ($connection instanceof Connection) {
            $connection->afterCommit($check);
        } else {
            $check();
        }
    }

    /** @param  array<string, mixed>  $row */
    private function insert(array $row): string
    {
        $id = Str::uuid7()->toString();
        $this->connection()->table('app.transactions')->insert(['org_id' => $this->orgId(), 'id' => $id, 'created_by' => $this->userId()] + $row);
        if (in_array($row['type'] ?? null, [TxType::Expense->value, TxType::TransferOut->value], true) && is_string($row['account_id'] ?? null)) {
            $this->watchOverdraft([$row['account_id']]);
        }

        return $id;
    }

    /** @param  Known|null  $known  conti già caricati (gli import), o null per leggerli dal database */
    private function method(string $accountId, ?PaymentMethod $method, ?array $known = null): PaymentMethod
    {
        if ($known !== null) {
            $account = Str::isUuid($accountId) ? ($known['accounts'][$accountId] ?? null) : null;
        } else {
            $row = Str::isUuid($accountId) ? $this->connection()->table('app.accounts')->where('id', $accountId)->first(['type', 'closed_at']) : null;
            $account = $row === null ? null : ['type' => is_string($row->type ?? null) ? $row->type : 'other', 'closed' => ($row->closed_at ?? null) !== null];
        }
        if ($account === null) {
            throw new LedgerError('Conto non valido.');
        }
        if ($account['closed']) {
            throw new LedgerError('Il conto è chiuso: riattivalo per registrare movimenti.');
        }

        return $method ?? AccountType::from($account['type'])->defaultMethod();
    }

    /** @param  Known|null  $known */
    private function categoryKind(string $categoryId, ?array $known = null): ?CategoryKind
    {
        if (! Str::isUuid($categoryId)) {
            return null;
        }
        $kind = $known !== null ? ($known['categories'][$categoryId] ?? null)
            : $this->connection()->table('app.categories')->where('id', $categoryId)->whereNull('deleted_at')->value('kind');

        return is_string($kind) ? CategoryKind::tryFrom($kind) : null;
    }

    /** @param  Known|null  $known */
    private function assertPerson(?string $personId, ?array $known = null): void
    {
        if ($personId !== null && (! Str::isUuid($personId) || ! ($known !== null ? isset($known['people'][$personId])
            : $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->exists()))) {
            throw new LedgerError('Persona non trovata.');
        }
    }

    /** @param  Known|null  $known */
    private function assertActivity(?string $activityId, ?array $known = null): void
    {
        if ($activityId !== null && (! Str::isUuid($activityId) || ! ($known !== null ? isset($known['activities'][$activityId])
            : $this->connection()->table('app.activities')->where('id', $activityId)->exists()))) {
            throw new LedgerError('Attività non trovata.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function transaction(Closure $callback): mixed
    {
        try {
            return $this->connection()->transaction($callback);
        } catch (QueryException $e) {
            // I rifiuti dei trigger (esercizio chiuso, conto chiuso…) arrivano come errori del database: all'operatore
            // si mostra il loro messaggio, nient'altro.
            if (($e->errorInfo[0] ?? null) === 'P0001' && is_string($e->errorInfo[2] ?? null)) {
                throw new LedgerError(trim((string) preg_replace('/^ERROR:\s*|\s*CONTEXT:.*$/s', '', $e->errorInfo[2])), 0, $e);
            }
            throw $e;
        }
    }

    public function lockedDescriptionsOf(string $personId): array
    {
        $row = $this->connection()->selectOne(<<<'SQL'
            SELECT count(*) FILTER (WHERE f.status <> 'open') AS closed,
                   count(*) FILTER (WHERE f.status = 'open' AND t.receipt_id IS NOT NULL) AS receipts
            FROM app.transactions t JOIN app.fiscal_years f ON f.org_id = t.org_id AND f.year = t.fiscal_year
            WHERE (t.person_id = ? OR t.payer_person_id = ?) AND t.description <> ''
        SQL, [$personId, $personId]);
        $v = is_object($row) ? get_object_vars($row) : [];

        return ['closed' => is_numeric($v['closed'] ?? null) ? (int) $v['closed'] : 0, 'receipts' => is_numeric($v['receipts'] ?? null) ? (int) $v['receipts'] : 0];
    }

    public function anonymizeDescriptions(string $personId, string $firstName, string $lastName): int
    {
        $first = preg_split('/\s+/u', trim($firstName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $last = preg_split('/\s+/u', trim($lastName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($first === [] && $last === []) {
            return 0;
        }
        // «Nome Cognome» e «Cognome Nome», con qualunque spazio in mezzo.
        $pattern = '/'.self::words([...$first, ...$last]).'|'.self::words([...$last, ...$first]).'/iu';

        $connection = $this->connection();
        $rows = $connection->table('app.transactions as t')
            ->join('app.fiscal_years as f', static function (JoinClause $j): void {
                $j->on('f.org_id', '=', 't.org_id')->on('f.year', '=', 't.fiscal_year');
            })
            ->where('f.status', 'open')->whereNull('t.receipt_id')->where('t.description', '<>', '')
            ->whereRaw('(t.person_id = ? OR t.payer_person_id = ?)', [$personId, $personId])
            ->orderBy('t.id')->get(['t.id', 't.description']);

        $n = 0;
        // Solo dentro questa transazione (true = locale): la guardia ammette il cambio della sola descrizione dei
        // movimenti di questa persona. Un errore annulla tutta la transazione, impostazione compresa.
        $connection->select("SELECT set_config('app.anonymizing', ?, true)", [$personId]);
        foreach ($rows as $r) {
            $v = get_object_vars($r);
            if (! is_string($v['id'] ?? null) || ! is_string($v['description'] ?? null)) {
                continue;
            }
            $clean = preg_replace($pattern, '[anonimizzato]', $v['description']);
            if (! is_string($clean) || $clean === $v['description']) {
                continue;
            }
            $connection->update('UPDATE app.transactions SET description = ? WHERE id = ?', [mb_substr($clean, 0, 255), $v['id']]);
            $n++;
        }

        // Nei movimenti di altre persone (dal plugin, PR 1413): solo un nome di almeno 5 caratteri, una forma alla volta.
        // La guardia ricalcola il valore atteso con la stessa espressione e lo stesso motore (PostgreSQL), quindi il
        // risultato è identico byte per byte: un preg_replace qui potrebbe differire su maiuscole accentate e spazi Unicode.
        // Le due forme si costruiscono con la stessa espressione con cui la guardia le legge dalla scheda (spazi ridotti a
        // uno secondo PostgreSQL), così un nome con spazi particolari non fa rifiutare l'aggiornamento.
        $row = $connection->selectOne(<<<'SQL'
            SELECT regexp_replace(regexp_replace(?::text || ' ' || ?::text, '^\s+|\s+$', '', 'g'), '\s+', ' ', 'g') AS direct,
                   regexp_replace(regexp_replace(?::text || ' ' || ?::text, '^\s+|\s+$', '', 'g'), '\s+', ' ', 'g') AS reversed
            SQL, [$firstName, $lastName, $lastName, $firstName]);
        $forms = is_object($row) ? array_filter(get_object_vars($row), is_string(...)) : [];
        $others = [];
        foreach (array_unique(array_values($forms)) as $form) {
            if (mb_strlen($form) < 5) {
                continue;
            }
            $connection->select("SELECT set_config('app.anonymizing_name', ?, true)", [json_encode([$form], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            foreach ($connection->select(self::OTHERS_SQL, [$form, $personId, $personId]) as $r) {
                $id = is_object($r) ? (get_object_vars($r)['id'] ?? null) : null;
                if (is_string($id)) {
                    $others[$id] = true;
                }
            }
        }
        $connection->select("SELECT set_config('app.anonymizing_name', '', true)");
        $connection->select("SELECT set_config('app.anonymizing', '', true)");

        if ($n + count($others) > 0) {
            $this->audit->record('ledger.descriptions_anonymized', 'app.people', $personId, ['count' => $n + count($others), 'own' => $n, 'others' => count($others)]);
        }

        return $n + count($others);
    }

    /**
     * Le parole del nome, nell'ordine dato, come espressione regolare: separate da qualunque spazio.
     *
     * @param  list<string>  $words
     */
    private static function words(array $words): string
    {
        return implode('\s+', array_map(static fn (string $w): string => preg_quote($w, '/'), $words));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }

    private function orgId(): string
    {
        return $this->context->require()->id;
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) ? $id : null;
    }

    private static function text(string $value, int $max): string
    {
        return mb_substr(trim($value), 0, $max);
    }
}
