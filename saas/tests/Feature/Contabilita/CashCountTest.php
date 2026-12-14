<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Core\Contracts\OrgRole;
use Illuminate\Support\Facades\DB;

// Verifica del saldo dei conti (dal plugin). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    $this->org = $this->createOrg('APS Prova');
});

it('registra la differenza; con la rettifica riallinea il saldo, senza no', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $fee = Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id;
        $l = app(Ledger::class);
        $l->recordIncome(new Income('2027-02-01', $cash, [new IncomeLine($fee, 10_000, 'Corso')], receipt: false));
        $l->recordIncome(new Income('2027-02-20', $cash, [new IncomeLine($fee, 5_000, 'Futuro')], receipt: false));

        // Alla data di oggi il gestionale dice 100 €: il movimento del 20/2 non conta ancora.
        expect($l->recordCashCount($cash, '2027-02-10', 9_500, false))->toBe(-500)
            ->and(DB::table('app.transactions')->where('description', 'Rettifica da verifica saldo')->count())->toBe(0);
        expect($l->recordCashCount($cash, '2027-02-10', 9_500, true, 'Mancano 5 euro'))->toBe(-500);
        $adj = DB::table('app.transactions')->where('description', 'Rettifica da verifica saldo')->sole();
        expect($adj->type)->toBe('expense')->and((int) $adj->amount_cents)->toBe(500)
            ->and($l->balances()[$cash])->toBe(14_500)
            ->and($l->recordCashCount($cash, '2027-02-10', 9_500, true))->toBe(0)
            ->and(DB::table('app.cash_counts')->count())->toBe(3)
            ->and(DB::table('app.cash_counts')->whereNotNull('adjustment_tx_id')->count())->toBe(1)
            ->and(fn () => $l->recordCashCount('00000000-0000-0000-0000-000000000000', '2027-02-10', 0, false))->toThrow(LedgerError::class, 'Conto non valido');
    });
});

it('dalla pagina dei conti: solo chi modifica la contabilità', function (): void {
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $cash = $this->orgContext()->run($this->org->id, static fn (): string => Account::query()->where('type', 'cash')->sole()->id);

    $this->actingAs($op)->post("/gestionale/conti/{$cash}/verifica", ['counted' => '12,50', 'adjust' => true])
        ->assertSessionHas('success', 'Verifica registrata: differenza 12,50 € (rettificata).');
    $this->actingAs($op)->post("/gestionale/conti/{$cash}/verifica", ['counted' => '12,50'])->assertSessionHas('success', 'Verifica registrata: il saldo coincide.');
    $this->actingAs($op)->post("/gestionale/conti/{$cash}/verifica", ['counted' => 'tanti'])->assertSessionHasErrors('counted');
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('audit.log')->where('action', 'ledger.cash_count')->count())->toBe(2));
});
