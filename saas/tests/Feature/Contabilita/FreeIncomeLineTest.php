<?php

declare(strict_types=1);

use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Receipt;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Contabilita\Receipts\ReceiptPdf;
use App\Modules\Core\Contracts\OrgRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Voce gratis (come il plugin; decisione di Audit del 14/12/2026): incasso a 0 € solo con uno sconto. Conta come pagata,
 * non sposta denaro: saldi, rendiconto e partita doppia non cambiano; la ricevuta di sole voci gratis vale 0 €. Dati inventati.
 */

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-05-20 10:00:00'));
    config(['saas.double_entry.enabled' => true]);
    $this->org = $this->createOrg('APS Prova');
    $this->orgContext()->enter($this->org->id);
    $this->cash = Account::query()->where('type', 'cash')->sole()->id;
    $this->fee = Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id;
    $this->ledger = app(Ledger::class);
});

it('registra la voce gratis accanto a una pagata: saldo, rendiconto e partita doppia contano solo l\'incassato', function (): void {
    $r = $this->ledger->recordIncome(new Income('2027-05-20', $this->cash, [
        new IncomeLine($this->fee, 3000, 'Corso'),
        new IncomeLine($this->fee, 0, 'Lezione di prova', discountCents: 1500, discountNote: 'open day'),
    ]));
    $free = Transaction::query()->findOrFail($r['transactions'][1]);
    $s = app(StatementService::class)->forYear(2027);

    expect($free->amount_cents)->toBe(0)->and($free->discount_cents)->toBe(1500)
        ->and($free->description)->toBe('Lezione di prova · sconto 15,00 € (open day)')
        ->and($this->ledger->balances()[$this->cash])->toBe(3000)
        ->and($s['totals']['income'])->toBe(3000)
        ->and(Receipt::query()->sole()->total_cents)->toBe(3000)
        ->and(app(ReceiptPdf::class)->snapshot($r['receipt_id'])['lines'][1]['amount'])->toBe(0);

    $journal = app(DoubleEntry::class)->journal(2027);
    foreach ($journal as $entry) {
        $debit = array_sum(array_column($entry['lines'], 'debit'));
        expect($debit)->toBe(array_sum(array_column($entry['lines'], 'credit')))->and($debit)->toBeGreaterThan(0);
    }
});

it('una ricevuta di sole voci gratis vale 0 € come nel plugin; storno e sostitutiva funzionano', function (): void {
    $only = $this->ledger->recordIncome(new Income('2027-05-20', $this->cash, [new IncomeLine($this->fee, 0, 'Prova', discountCents: 2000)]));
    expect(Receipt::query()->findOrFail($only['receipt_id'])->total_cents)->toBe(0)
        ->and(app(ReceiptPdf::class)->render(app(ReceiptPdf::class)->snapshot($only['receipt_id'])))->toContain('0,00');

    $mixed = $this->ledger->recordIncome(new Income('2027-05-20', $this->cash, [
        new IncomeLine($this->fee, 0, 'Prova', discountCents: 2000),
        new IncomeLine($this->fee, 2500, 'Mese'),
    ]));
    $this->ledger->void($mixed['transactions'][1], 'Errore');
    expect($this->ledger->issueReplacementReceipt($mixed['receipt_id']))->toBe('3/2027')
        ->and(Receipt::query()->where('replaces_id', $mixed['receipt_id'])->sole()->total_cents)->toBe(0)
        ->and($this->ledger->balances()[$this->cash])->toBe(0);
});

it('lo zero resta vietato senza sconto, per le spese e per i giroconti, anche con query scritte a mano', function (): void {
    expect(fn () => $this->ledger->recordIncome(new Income('2027-05-20', $this->cash, [new IncomeLine($this->fee, 0, 'Niente')])))->toThrow(LedgerError::class, 'importo non valido');

    $row = fn (string $type, int $discount): array => [
        'org_id' => $this->org->id, 'id' => (string) Str::uuid7(), 'tx_date' => '2027-05-20', 'fiscal_year' => 2027, 'type' => $type,
        'amount_cents' => 0, 'discount_cents' => $discount, 'account_id' => $this->cash, 'method' => 'cash', 'category_id' => $this->fee,
    ];
    expect(fn () => DB::transaction(fn () => DB::table('app.transactions')->insert($row('income', 0))))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('app.transactions')->insert($row('expense', 500))))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('app.transactions')->insert($row('transfer_in', 500))))->toThrow(QueryException::class);
});

it('dal modulo: zero accettato solo con lo sconto', function (): void {
    $this->orgContext()->leave();
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $post = fn (array $line) => $this->actingAs($op)->post('/gestionale/prima-nota/incassi', [
        'date' => '2027-05-20', 'account_id' => $this->cash, 'receipt' => false, 'lines' => [['category_id' => $this->fee] + $line],
    ]);

    $post(['amount' => '0', 'discount' => '15,00', 'discount_note' => 'open day'])->assertSessionHasNoErrors();
    $post(['amount' => '0'])->assertSessionHasErrors('lines.0.amount');
    $this->orgContext()->run($this->org->id, fn () => expect(Transaction::query()->sole()->discount_cents)->toBe(1500));
});
