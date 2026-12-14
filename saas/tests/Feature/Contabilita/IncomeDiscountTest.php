<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\OrgRole;

// Sconto con motivo sulla voce di un incasso (come il plugin). Dati inventati.

beforeEach(function (): void {
    $this->org = $this->createOrg('APS Prova');
});

it('registra lo sconto accanto all\'importo incassato, con il motivo nella descrizione; il saldo conta solo l\'incassato', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $fee = Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id;
        $l = app(Ledger::class);
        $r = $l->recordIncome(new Income(now()->toDateString(), $cash, [
            new IncomeLine($fee, 3000, 'Corso di yoga', discountCents: 1000, discountNote: 'open day'),
            new IncomeLine($fee, 2000, '', discountCents: 500),
            new IncomeLine($fee, 4000, 'Senza sconto'),
        ], receipt: false));
        $rows = Transaction::query()->whereIn('id', $r['transactions'])->orderBy('amount_cents')->get();

        expect($rows->pluck('description')->all())->toBe(['Sconto 5,00 €', 'Corso di yoga · sconto 10,00 € (open day)', 'Senza sconto'])
            ->and($rows->pluck('discount_cents')->all())->toBe([500, 1000, 0])
            ->and($l->balances()[$cash])->toBe(9000)
            ->and($l->settledAmounts($r['transactions']))->toBe([$r['transactions'][0] => 4000, $r['transactions'][1] => 2500, $r['transactions'][2] => 4000])
            ->and($l->liveAmounts([$r['transactions'][0]]))->toBe([$r['transactions'][0] => 3000])
            ->and($l->settledAmounts([]))->toBe([])
            ->and(fn () => $l->recordIncome(new Income(now()->toDateString(), $cash, [new IncomeLine($fee, 100, discountCents: -1)], receipt: false)))
            ->toThrow(LedgerError::class, 'sconto non valido');
    });
});

it('dal modulo della prima nota', function (): void {
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    [$cash, $fee] = $this->orgContext()->run($this->org->id, static fn (): array => [
        Account::query()->where('type', 'cash')->sole()->id, Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id,
    ]);

    $this->actingAs($op)->post('/gestionale/prima-nota/incassi', [
        'date' => now()->toDateString(), 'account_id' => $cash, 'receipt' => false,
        'lines' => [['category_id' => $fee, 'amount' => '25,00', 'description' => 'Corso', 'discount' => '5,00', 'discount_note' => 'fratelli']],
    ])->assertSessionHasNoErrors();
    $this->actingAs($op)->post('/gestionale/prima-nota/incassi', [
        'date' => now()->toDateString(), 'account_id' => $cash, 'receipt' => false,
        'lines' => [['category_id' => $fee, 'amount' => '25,00', 'discount' => 'tanto']],
    ])->assertSessionHasErrors('lines.0.discount');

    $this->orgContext()->run($this->org->id, fn () => expect(Transaction::query()->sole())
        ->description->toBe('Corso · sconto 5,00 € (fratelli)')->discount_cents->toBe(500)->amount_cents->toBe(2500));
});
