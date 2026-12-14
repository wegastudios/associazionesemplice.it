<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\AccountType;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\AccountService;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\LedgerService;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Contabilita\Ledger\StatementSnapshots;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Receipt;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Soci\Models\Person;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Prima nota: si lavora dentro un'associazione con i dati di partenza (categorie, cassa, esercizio in corso).
 */

beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
    $this->orgContext()->enter($this->org->id);
    $this->ledger = app(Ledger::class);
    $this->cash = Account::query()->where('type', 'cash')->sole();
    $this->bank = app(AccountService::class)->create('Conto corrente', AccountType::Bank, 100000);
    $this->cat = fn (CategoryKind $kind): string => Category::query()->where('kind', $kind)->sole()->id;
    $this->today = now()->toDateString();
});

function income(string $account, array $lines, ?string $person = null, bool $receipt = true, ?string $date = null): Income
{
    return new Income($date ?? now()->toDateString(), $account, $lines, null, $person, $receipt);
}

it('prepara categorie, cassa ed esercizio per ogni nuova associazione', function (): void {
    expect(Category::query()->count())->toBe(8)
        ->and($this->cash->name)->toBe('Cassa contanti')
        ->and(app(FiscalYearService::class)->all()[0])->toMatchArray(['year' => (int) now()->format('Y'), 'status' => 'open'])
        ->and(DB::table('audit.log')->where('action', 'accounting.seeded')->count())->toBe(1);
});

it('registra un incasso con più voci e una ricevuta numerata senza buchi', function (): void {
    $socio = Person::create(['first_name' => 'Mario', 'last_name' => 'Rossi']);
    $year = (int) now()->format('Y');

    $first = $this->ledger->recordIncome(income($this->cash->id, [
        new IncomeLine(($this->cat)(CategoryKind::Membership), 3000, 'Quota '.$year),
        new IncomeLine(($this->cat)(CategoryKind::ActivityFee), 12000, 'Corso', $year.'-09'),
    ], $socio->id));
    $second = $this->ledger->recordIncome(income($this->bank->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 5000)]));
    $noReceipt = $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::OtherIncome), 100)], receipt: false));

    expect($first['receipt'])->toBe("1/{$year}")
        ->and($first['transactions'])->toHaveCount(2)
        ->and($second['receipt'])->toBe("2/{$year}")
        ->and($noReceipt['receipt'])->toBeNull()
        ->and(Receipt::query()->findOrFail($first['receipt_id'])->total_cents)->toBe(15000);

    $tx = Transaction::query()->findOrFail($first['transactions'][1]);
    expect($tx->method->value)->toBe('cash')
        ->and($tx->competence_month)->toBe($year.'-09')
        ->and($tx->person_id)->toBe($socio->id);

    expect($this->ledger->balances())->toEqual([
        $this->cash->id => 15100,
        $this->bank->id => 105000,
    ])->and($this->ledger->balances())->toEqual(app(LedgerService::class)->recomputedBalances());
});

it('registra spese e giroconti e tiene i saldi allineati', function (): void {
    $this->ledger->recordExpense(new Expense($this->today, $this->bank->id, ($this->cat)(CategoryKind::GeneralCost), 25000, description: 'Affitto'));
    $transfer = $this->ledger->recordTransfer($this->today, $this->bank->id, $this->cash->id, 5000, 'Prelievo');

    $legs = Transaction::query()->where('transfer_id', $transfer)->orderBy('type')->get();
    expect($legs->pluck('type')->map->value->all())->toBe(['transfer_in', 'transfer_out'])
        ->and($this->ledger->balances())->toEqual([$this->cash->id => 5000, $this->bank->id => 70000])
        ->and($this->ledger->balances())->toEqual(app(LedgerService::class)->recomputedBalances());
});

it('rifiuta categorie, importi, conti e persone non validi', function (): void {
    $income = ($this->cat)(CategoryKind::Membership);
    $expense = ($this->cat)(CategoryKind::GeneralCost);

    expect(fn () => $this->ledger->recordIncome(income($this->cash->id, [])))->toThrow(LedgerError::class, 'almeno una riga')
        ->and(fn () => $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine($expense, 100)])))->toThrow(LedgerError::class, 'voce non valida')
        ->and(fn () => $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine($income, 0)])))->toThrow(LedgerError::class, 'importo')
        ->and(fn () => $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine($income, 100, '', '2026-13')])))->toThrow(LedgerError::class, 'competenza')
        ->and(fn () => $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine($income, 100)], (string) Str::uuid7())))->toThrow(LedgerError::class, 'Persona')
        ->and(fn () => $this->ledger->recordIncome(income((string) Str::uuid7(), [new IncomeLine($income, 100)])))->toThrow(LedgerError::class, 'Conto')
        ->and(fn () => $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine($income, 100)], date: '2026-02-30')))->toThrow(LedgerError::class, 'Data')
        ->and(fn () => $this->ledger->recordExpense(new Expense($this->today, $this->cash->id, $income, 100)))->toThrow(LedgerError::class, 'spesa')
        ->and(fn () => $this->ledger->recordTransfer($this->today, $this->cash->id, $this->cash->id, 100))->toThrow(LedgerError::class, 'diversi');

    expect(Transaction::query()->count())->toBe(0);
});

it('storna un giroconto intero e una riga sola della ricevuta, che risulta annullata senza riusare il numero', function (): void {
    $year = (int) now()->format('Y');
    $receipt = $this->ledger->recordIncome(income($this->cash->id, [
        new IncomeLine(($this->cat)(CategoryKind::Membership), 3000),
        new IncomeLine(($this->cat)(CategoryKind::ActivityFee), 2000),
    ]));
    $transfer = $this->ledger->recordTransfer($this->today, $this->bank->id, $this->cash->id, 1000);

    expect($this->ledger->void($receipt['transactions'][1], 'Errore di battitura'))->toBe(1);
    $leg = Transaction::query()->where('transfer_id', $transfer)->firstOrFail();
    expect($this->ledger->void($leg->id, ''))->toBe(2);

    expect(Receipt::query()->findOrFail($receipt['receipt_id'])->void_reason)->toBe('Errore di battitura')
        ->and(Transaction::query()->whereNull('voided_at')->pluck('id')->all())->toBe([$receipt['transactions'][0]])
        ->and(Transaction::query()->where('transfer_id', $transfer)->pluck('void_reason')->unique()->all())->toBe(['Annullato'])
        ->and($this->ledger->balances())->toEqual([$this->cash->id => 3000, $this->bank->id => 100000])
        ->and(fn () => $this->ledger->void($leg->id, 'di nuovo'))->toThrow(LedgerError::class, 'già annullato');

    $next = $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 500)]));
    expect($next['receipt'])->toBe("2/{$year}");
});

it('non lascia modificare né cancellare la prima nota, nemmeno con query scritte a mano', function (): void {
    $id = $this->ledger->recordExpense(new Expense($this->today, $this->cash->id, ($this->cat)(CategoryKind::GeneralCost), 1000));

    expect(fn () => DB::transaction(fn () => DB::table('app.transactions')->where('id', $id)->update(['amount_cents' => 1])))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => DB::table('app.transactions')->where('id', $id)->delete()))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => DB::table('app.account_balances')->update(['balance_cents' => 999999])))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => DB::table('app.receipts')->update(['number' => 99])))
        ->toThrow(QueryException::class, 'permission denied');

    // Un inserimento scritto a mano passa comunque dai controlli del database.
    expect(fn () => DB::transaction(fn () => DB::table('app.transactions')->insert([
        'org_id' => $this->org->id, 'id' => (string) Str::uuid7(), 'tx_date' => $this->today, 'fiscal_year' => 2001,
        'type' => 'income', 'amount_cents' => 100, 'account_id' => $this->cash->id, 'method' => 'cash',
        'category_id' => ($this->cat)(CategoryKind::Donation),
    ])))->toThrow(QueryException::class);
});

it('in un esercizio chiuso non entra né si storna nulla, finché non si riapre', function (): void {
    $year = (int) now()->format('Y');
    $years = app(FiscalYearService::class);
    $id = $this->ledger->recordExpense(new Expense($this->today, $this->cash->id, ($this->cat)(CategoryKind::GeneralCost), 1000));

    $years->close($year);

    expect(fn () => $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 100)])))
        ->toThrow(LedgerError::class, "anno fiscale {$year} è chiuso")
        ->and(fn () => $this->ledger->void($id, 'x'))->toThrow(LedgerError::class, 'chiuso')
        ->and(fn () => $years->reopen($year, ' '))->toThrow(LedgerError::class, 'perché');

    $years->reopen($year, 'Correzione richiesta dal commercialista');
    expect($this->ledger->void($id, 'x'))->toBe(1)
        ->and(DB::table('audit.log')->whereIn('action', ['fiscal_year.closed', 'fiscal_year.reopened'])->count())->toBe(2);
});

it('crea da sé l\'esercizio solare di una data nuova e rifiuta esercizi sovrapposti', function (): void {
    $years = app(FiscalYearService::class);
    $next = (int) now()->format('Y') + 1;

    $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 100)], date: "{$next}-03-15"));

    expect(collect($years->all())->pluck('year')->all())->toContain($next)
        ->and(fn () => $years->create($next + 1, "{$next}-09-01"))->toThrow(LedgerError::class, 'sovrappone');
});

it('non chiude un conto con un saldo e rifiuta i movimenti su un conto chiuso', function (): void {
    $accounts = app(AccountService::class);

    expect(fn () => $accounts->close($this->bank->id))->toThrow(LedgerError::class, '1.000,00 €');

    $this->ledger->recordTransfer($this->today, $this->bank->id, $this->cash->id, 100000);
    $accounts->close($this->bank->id);

    expect(fn () => $this->ledger->recordExpense(new Expense($this->today, $this->bank->id, ($this->cat)(CategoryKind::GeneralCost), 100)))
        ->toThrow(LedgerError::class, 'conto è chiuso');
});

it('prepara il rendiconto per cassa senza storni né giroconti', function (): void {
    $year = (int) now()->format('Y');
    $this->ledger->recordIncome(income($this->cash->id, [
        new IncomeLine(($this->cat)(CategoryKind::Membership), 3000),
        new IncomeLine(($this->cat)(CategoryKind::Membership), 3000),
    ]));
    $voided = $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 9999)]));
    $this->ledger->void($voided['transactions'][0], 'Errore');
    $this->ledger->recordExpense(new Expense($this->today, $this->bank->id, ($this->cat)(CategoryKind::GeneralCost), 2500));
    $this->ledger->recordTransfer($this->today, $this->bank->id, $this->cash->id, 7000);

    $s = app(StatementService::class)->forYear($year);

    expect($s['income'])->toBe([['group' => 'Entrate da quote associative', 'category' => 'Quota associativa', 'cents' => 6000]])
        ->and($s['expense'])->toBe([['group' => 'Uscite di supporto generale', 'category' => 'Costi generali (affitto, utenze, assicurazione)', 'cents' => 2500]])
        ->and($s['totals'])->toBe(['income' => 6000, 'expense' => 2500, 'result' => 3500])
        ->and($s['accounts'])->toBe([
            ['name' => 'Cassa contanti', 'opening' => 0, 'closing' => 13000],
            ['name' => 'Conto corrente', 'opening' => 100000, 'closing' => 90500],
        ]);
});

it('dà gli stessi saldi di inizio e fine anno della somma di tutti i movimenti, con l\'anno chiuso e con quello aperto', function (): void {
    $year = (int) now()->format('Y');
    $prev = $year - 1;
    // Anno prima: entrate, uscite, giroconto e uno storno.
    $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 4000)], null, false, "{$prev}-03-10"));
    $this->ledger->recordExpense(new Expense("{$prev}-05-02", $this->bank->id, ($this->cat)(CategoryKind::GeneralCost), 1500));
    $this->ledger->recordTransfer("{$prev}-07-01", $this->bank->id, $this->cash->id, 2000);
    $gone = $this->ledger->recordIncome(income($this->bank->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 777)], null, false, "{$prev}-09-09"));
    $this->ledger->void($gone['transactions'][0], 'Errore');
    // Anno in corso.
    $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::Membership), 3000)]));
    $this->ledger->recordExpense(new Expense($this->today, $this->bank->id, ($this->cat)(CategoryKind::GeneralCost), 900));

    // Il calcolo di prima: saldo iniziale del conto più tutti i movimenti non stornati prima e fino alla fine dell'anno.
    $legacy = function (int $y): array {
        $fy = DB::table('app.fiscal_years')->where('year', $y)->first(['starts_on', 'ends_on']);
        $rows = DB::select(<<<'SQL'
            SELECT a.name,
                   a.opening_cents + coalesce(sum(CASE WHEN t.type IN ('income', 'transfer_in') THEN t.amount_cents ELSE -t.amount_cents END) FILTER (WHERE t.tx_date < ?), 0) AS opening,
                   a.opening_cents + coalesce(sum(CASE WHEN t.type IN ('income', 'transfer_in') THEN t.amount_cents ELSE -t.amount_cents END) FILTER (WHERE t.tx_date <= ?), 0) AS closing
            FROM app.accounts a LEFT JOIN app.transactions t ON t.org_id = a.org_id AND t.account_id = a.id AND t.voided_at IS NULL
            GROUP BY a.id, a.name, a.opening_cents, a.sort_order ORDER BY a.sort_order, a.name
        SQL, [$fy->starts_on, $fy->ends_on]);

        return array_map(static fn (object $r): array => ['name' => $r->name, 'opening' => (int) $r->opening, 'closing' => (int) $r->closing], $rows);
    };
    $statements = app(StatementService::class);
    expect($statements->forYear($prev)['accounts'])->toBe($legacy($prev))
        ->and($statements->forYear($year)['accounts'])->toBe($legacy($year));

    // Chiuso l'anno prima, i saldi di inizio dell'anno aperto sono quelli di fine anno della fotografia; un conto nuovo
    // (dopo una chiusura nasce a zero) parte da zero.
    app(FiscalYearService::class)->close($prev);
    $new = app(AccountService::class)->create('Conto nuovo', AccountType::Bank, 0);
    $this->ledger->recordIncome(income($new->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 500)], null, false));
    $closing = array_column(app(StatementSnapshots::class)->forYear($prev)['statement']['accounts'], 'closing', 'name');
    $open = $statements->forYear($year)['accounts'];
    expect($open)->toBe($legacy($year))
        ->and(array_column($open, 'opening', 'name'))->toEqual([...$closing, 'Conto nuovo' => 0])
        ->and(array_column($open, 'closing', 'name'))->toEqual(['Cassa contanti' => 9000, 'Conto corrente' => 95600, 'Conto nuovo' => 500]);
});

it('non tocca i movimenti di un\'altra associazione', function (): void {
    $id = $this->ledger->recordExpense(new Expense($this->today, $this->cash->id, ($this->cat)(CategoryKind::GeneralCost), 1000));
    $other = $this->createOrg('Circolo Beta');

    $this->orgContext()->run($other->id, function () use ($id): void {
        expect(fn () => app(Ledger::class)->void($id, 'x'))->toThrow(LedgerError::class, 'non trovato')
            ->and(fn () => app(Ledger::class)->recordExpense(new Expense(now()->toDateString(), $this->cash->id, Category::query()->where('kind', 'general_cost')->sole()->id, 100)))
            ->toThrow(LedgerError::class, 'Conto non valido');
    });

    expect(Transaction::query()->findOrFail($id)->voided_at)->toBeNull();
});

it('registra la commissione di incasso del conto come costo generale, solo se il conto ne ha una', function (): void {
    $donation = ($this->cat)(CategoryKind::Donation);
    $this->ledger->recordIncome(income($this->bank->id, [new IncomeLine($donation, 10000)]));
    expect(Transaction::query()->where('type', 'expense')->count())->toBe(0);

    app(AccountService::class)->setFee($this->bank->id, 25, 150);
    $this->ledger->recordIncome(income($this->bank->id, [new IncomeLine($donation, 10000)]));
    $fee = Transaction::query()->where('type', 'expense')->sole();

    expect($fee->amount_cents)->toBe(175)
        ->and($fee->account_id)->toBe($this->bank->id)
        ->and($fee->description)->toBe('Commissione di incasso (stima): Conto corrente')
        ->and(Category::query()->find($fee->category_id)->kind->value)->toBe('general_cost');

    // L'import dello storico non aggiunge commissioni.
    $this->ledger->recordIncome(new Income(now()->toDateString(), $this->bank->id, [new IncomeLine($donation, 10000)], null, null, false, null, null, false));
    expect(Transaction::query()->where('type', 'expense')->count())->toBe(1);
});

it('la commissione ha limiti: al massimo 20 euro e 25 per cento', function (): void {
    $accounts = app(AccountService::class);

    expect(fn () => $accounts->setFee($this->bank->id, 2001, 0))->toThrow(LedgerError::class)
        ->and(fn () => $accounts->setFee($this->bank->id, 0, 2501))->toThrow(LedgerError::class)
        ->and($accounts->setFee($this->bank->id, 2000, 2500)->fee_bp)->toBe(2500);
});

it('gli esercizi si chiudono in ordine e si riapre solo l\'ultimo chiuso', function (): void {
    $years = app(FiscalYearService::class);
    $old = (int) now()->subYear()->format('Y');
    $current = (int) now()->format('Y');
    $this->ledger->recordExpense(new Expense(now()->subYear()->format('Y-m-d'), $this->cash->id, ($this->cat)(CategoryKind::GeneralCost), 500));
    $this->ledger->recordExpense(new Expense($this->today, $this->cash->id, ($this->cat)(CategoryKind::GeneralCost), 700));

    expect(fn () => $years->close($current))->toThrow(LedgerError::class, "chiudi il {$old}");

    $years->close($old);
    $years->close($current);

    expect(fn () => $years->reopen($old, 'Correzione'))->toThrow(LedgerError::class, "riapri il {$current}");

    $years->reopen($current, 'Correzione');
    $years->reopen($old, 'Correzione');
    expect(DB::table('app.fiscal_years')->where('status', 'open')->count())->toBe(2);
});

it('non registra movimenti con data in un anno precedente a uno chiuso e non crea da sé quell\'anno', function (): void {
    $years = app(FiscalYearService::class);
    $current = (int) now()->format('Y');
    $old = $current - 1;
    $years->close($current);
    $rows = DB::table('app.fiscal_years')->count();

    expect(fn () => $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 100)], date: "{$old}-06-10")))
        ->toThrow(LedgerError::class, 'precede l\'anno fiscale')
        ->and(fn () => $this->ledger->recordExpense(new Expense("{$old}-06-10", $this->cash->id, ($this->cat)(CategoryKind::GeneralCost), 100)))
        ->toThrow(LedgerError::class, 'già chiuso')
        ->and(fn () => $this->ledger->recordTransfer("{$old}-06-10", $this->cash->id, $this->bank->id, 100))
        ->toThrow(LedgerError::class, 'già chiuso')
        ->and(fn () => $years->create($old, "{$old}-01-01"))->toThrow(LedgerError::class, 'già chiuso')
        ->and(DB::table('app.fiscal_years')->count())->toBe($rows)
        ->and(DB::table('app.transactions')->count())->toBe(0);

    // Riaperto l'ultimo anno, si torna a registrare.
    $years->reopen($current, 'Correzione');
    $this->ledger->recordIncome(income($this->cash->id, [new IncomeLine(($this->cat)(CategoryKind::Donation), 100)], date: "{$old}-06-10"));
    expect(DB::table('app.transactions')->count())->toBe(1);
});

it('il database rifiuta un movimento in un anno vuoto che precede un anno chiuso', function (): void {
    $years = app(FiscalYearService::class);
    $current = (int) now()->format('Y');
    $old = $current - 1;
    $years->close($current);
    DB::table('app.fiscal_years')->insert(['org_id' => $this->org->id, 'year' => $old, 'starts_on' => "{$old}-01-01", 'ends_on' => "{$old}-12-31"]);

    expect(fn () => DB::transaction(fn () => DB::table('app.transactions')->insert([
        'org_id' => $this->org->id, 'id' => (string) Str::uuid7(), 'tx_date' => "{$old}-06-10", 'fiscal_year' => $old,
        'type' => 'income', 'amount_cents' => 100, 'account_id' => $this->cash->id, 'method' => 'cash',
        'category_id' => ($this->cat)(CategoryKind::Donation),
    ])))->toThrow(QueryException::class, 'precede un anno già chiuso');
});

it('alla chiusura pretende chiusi tutti gli anni precedenti, anche vuoti', function (): void {
    $years = app(FiscalYearService::class);
    $current = (int) now()->format('Y');
    $years->create($current - 1, ($current - 1).'-01-01');

    expect(fn () => $years->close($current))->toThrow(LedgerError::class, 'chiudi il '.($current - 1));
    $years->close($current - 1);
    $years->close($current);
    expect(DB::table('app.fiscal_years')->where('status', 'closed')->count())->toBe(2);
});

it('dopo la chiusura di un anno un conto nuovo non nasce con un saldo iniziale', function (): void {
    $accounts = app(AccountService::class);
    $years = app(FiscalYearService::class);
    $current = (int) now()->format('Y');
    $years->close($current);

    expect(fn () => $accounts->create('Cassa nuova', AccountType::Cash, 5000))->toThrow(LedgerError::class, 'anno fiscale chiuso')
        ->and(fn () => $accounts->update($this->bank->id, 'Conto corrente', AccountType::Bank, 1))->toThrow(LedgerError::class, 'anno fiscale chiuso')
        ->and($accounts->create('Cassa nuova', AccountType::Cash, 0)->opening_cents)->toBe(0);

    $years->reopen($current, 'Correzione');
    expect($accounts->create('Cassa due', AccountType::Cash, 5000)->opening_cents)->toBe(5000);
});
