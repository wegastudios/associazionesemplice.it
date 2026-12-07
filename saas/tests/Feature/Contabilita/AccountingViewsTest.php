<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Fiscal\AccountingViews;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Core\Contracts\OrgRole;
use Inertia\Testing\AssertableInertia as Assert;

// Cassa e competenza in Fiscalità (titolare 4/12/2026, opzione 2: come il Plugin Pro Fiscale). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-10 10:00:00'));
    config(['saas.funds.enabled' => true, 'saas.accounting_views.enabled' => true]);
    $this->org = $this->createOrg('Circolo Kappa');
});

/** Incasso di 50,00 € nel 2026 con 10,00 € nel fondo; il rimborso si paga nel 2027. */
function avFundPaidNextYear(): void
{
    $funds = app(FundService::class);
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
    $tx = app(Ledger::class)->recordIncome(new Income('2026-03-10', $cash, [new IncomeLine($donation, 5000)], null, null, false))['transactions'][0];
    $id = $funds->create('Rimborso — Gita', null, null, 0, null);
    $funds->shareToFund($id, 1000, '2026-03-10', $tx, 'Parte del pagamento');
    app(FiscalYearService::class)->yearFor('2027-02-01');
    test()->travelTo(new DateTimeImmutable('2027-02-01 10:00:00'));
    expect($funds->settle($id, $cash, null, '2027-02-01', true, null))->toBe(1000);
}

it('doppia vista e raccordo: dal risultato per cassa a quello per competenza, riga per riga', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        avFundPaidNextYear();
        $views = app(AccountingViews::class);
        $statements = app(StatementService::class);
        $y26 = app(FiscalYearService::class)->yearFor('2026-03-10');
        $y27 = app(FiscalYearService::class)->yearFor('2027-02-01');

        expect($statements->forYear($y26)['totals']['result'])->toBe(4000)
            ->and($statements->forYear($y26, true)['totals']['result'])->toBe(5000)
            ->and($statements->forYear($y27)['totals']['result'])->toBe(0)
            ->and($statements->forYear($y27, true)['totals']['result'])->toBe(-1000);
        foreach ([$y26, $y27] as $year) {
            $r = $views->reconciliation($year);
            expect($r['cash'] + array_sum(array_column($r['lines'], 'cents')))->toBe($r['accrual']);
        }
        expect($views->reconciliation($y26)['lines'])->toBe([['label' => 'meno gli accantonamenti per i rimborsi dell\'anno', 'cents' => -1000]])
            ->and($views->reconciliation($y27)['lines'])->toBe([['label' => 'più i rimborsi pagati nell\'anno a carico dei fondi accantonati', 'cents' => 1000]]);

        // Gestione per cassa pura: il rendiconto è solo per cassa.
        $views->setCashOnly(true);
        expect($views->cashOnly())->toBeTrue()
            ->and($statements->forYear($y26)['totals']['result'])->toBe(5000);
    });
});

it('la pagina mostra la vista per cassa e il raccordo; la scelta si cambia; spenta non c\'è niente', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $year = $this->orgContext()->run($this->org->id, function (): int {
        avFundPaidNextYear();

        return app(FiscalYearService::class)->yearFor('2026-03-10');
    });
    $this->actingAs($op)->get('/gestionale/rendiconto/'.$year)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('views.cash_only', false)->where('views.cash.result', '50,00 €')
            ->where('views.reconciliation.accrual', '40,00 €')->where('views.can_change', true));
    $this->actingAs($op)->put('/gestionale/rendiconto/gestione', ['cash_only' => true])->assertSessionHas('success', 'Scelta salvata.');
    $this->actingAs($op)->get('/gestionale/rendiconto/'.$year)
        ->assertInertia(fn (Assert $page) => $page->where('views.cash_only', true)->where('statement.totals.result', '50,00 €'));

    config(['saas.accounting_views.enabled' => false]);
    $this->actingAs($op)->put('/gestionale/rendiconto/gestione', ['cash_only' => false])->assertNotFound();
    $this->actingAs($op)->get('/gestionale/rendiconto/'.$year)
        ->assertInertia(fn (Assert $page) => $page->where('views', null)->where('statement.totals.result', '40,00 €'));
});
