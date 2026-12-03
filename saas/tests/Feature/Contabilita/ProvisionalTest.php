<?php

declare(strict_types=1);

use App\Modules\Contabilita\Budget\BudgetService;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Fiscal\ProvisionalAddOnData;
use App\Modules\Contabilita\Fiscal\ProvisionalSettings;
use App\Modules\Contabilita\Fiscal\ProvisionalStatement;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\BudgetRules;
use App\Modules\Contabilita\Rules\ProvisionalRules;
use App\Modules\Core\Contracts\OrgRole;
use Inertia\Testing\AssertableInertia as Assert;

// Rendiconto provvisorio (add-on Fiscale, dal plugin BalanceWatch). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-06-15 10:00:00'));
    config(['saas.provisional_statement.enabled' => true, 'saas.budget.enabled' => true]);
    $this->org = $this->createOrg('Circolo Provvisorio');
});

/**
 * Movimenti: 1.000 € di donazioni a marzo, 600 € di spese generali ad aprile, una quota di 300 € incassata e restituita a
 * maggio, 500 € di quote a giugno.
 *
 * @return Closure(CategoryKind): string
 */
function provisionalLedger(): Closure
{
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $cat = static fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
    $ledger = app(Ledger::class);
    $ledger->recordIncome(new Income('2026-03-01', $cash, [new IncomeLine($cat(CategoryKind::Donation), 100000)], receipt: false));
    $ledger->recordExpense(new Expense('2026-04-01', $cash, $cat(CategoryKind::GeneralCost), 60000, description: 'Affitto'));
    $ledger->recordIncome(new Income('2026-05-02', $cash, [new IncomeLine($cat(CategoryKind::Membership), 30000)], receipt: false));
    $ledger->recordExpense(new Expense('2026-05-10', $cash, $cat(CategoryKind::Membership), 30000, description: 'Quota restituita', reversal: true));
    $ledger->recordIncome(new Income('2026-06-05', $cash, [new IncomeLine($cat(CategoryKind::Membership), 50000)], receipt: false));

    return $cat;
}

it('situazione: fine del mese scorso, mese in corso, stima e avviso, quota del preventivo', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $cat = provisionalLedger();
        $budgets = app(BudgetService::class);
        $budgets->setLines($budgets->save(null, 2026, '', ''), [$cat(CategoryKind::GeneralCost) => '1.200,00']);

        $s = app(ProvisionalStatement::class)->status();
        expect($s)->not->toBeNull()
            ->and($s['year'])->toBe(2026)
            ->and($s['completed_months'])->toBe(5)
            ->and($s['provisional_to'])->toBe('2026-05-31')
            ->and($s['provisional'])->toBe(['income' => 100000, 'expense' => 60000, 'result' => 40000])
            ->and($s['month'])->toBe(['income' => 50000, 'expense' => 0, 'result' => 50000])
            ->and($s['to_date'])->toBe(['income' => 150000, 'expense' => 60000, 'result' => 90000])
            ->and($s['projection'])->toBe(ProvisionalRules::projection(150000, 60000, 166, 365))
            ->and($s['enough'])->toBeTrue()
            ->and(array_column($s['alerts'], 'kind'))->toBe([ProvisionalRules::SURPLUS])
            ->and($s['budget'])->toMatchArray(['expense' => 120000, 'share_expense' => 50000]);
        $rent = array_values(array_filter($s['rows'], static fn (array $r): bool => $r['type'] === 'expense'))[0];
        expect($rent)->toMatchArray(['planned' => 50000, 'actual' => 60000, 'status' => BudgetRules::OVER]);

        app(ProvisionalSettings::class)->save(['provisional_alerts' => 0]);
        expect(app(ProvisionalStatement::class)->alerts())->toBe([]);
    });
});

it('situazione di fine mese: una volta sola, ricostruita se tardiva, e i mesi dell\'anno appena finito', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        provisionalLedger();
        $p = app(ProvisionalStatement::class);

        expect($p->takeMissing('2026-06-03'))->toBe(5)
            ->and($p->takeMissing('2026-06-15'))->toBe(0);
        $snaps = $p->snapshots(2026);
        expect(array_column($snaps, 'month'))->toBe(['2026-05', '2026-04', '2026-03', '2026-02', '2026-01'])
            ->and($snaps[0])->toMatchArray(['month_income' => 0, 'ytd_income' => 100000, 'ytd_expense' => 60000, 'source' => 'monthly'])
            ->and($snaps[4]['source'])->toBe('rebuilt')
            ->and($p->snapshotYears())->toBe([2026]);

        // Gennaio dell'anno dopo, anno 2027 non ancora aperto: si salvano i mesi che mancano del 2026.
        expect($p->takeMissing('2027-01-05'))->toBe(7)
            ->and($p->snapshots(2026)[0])->toMatchArray(['month' => '2026-12', 'ytd_income' => 150000, 'source' => 'monthly']);

        $data = app(ProvisionalAddOnData::class);
        expect($data->count())->toBe(12)->and($data->purge())->toBe(12)->and($p->snapshots())->toBe([]);
    });
});

it('le pagine: spente rispondono 404; accese mostrano la situazione, salvano le impostazioni e scaricano lo storico', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, static function (): void {
        provisionalLedger();
        app(ProvisionalStatement::class)->takeMissing('2026-06-03');
    });

    config(['saas.provisional_statement.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/rendiconto-provvisorio')->assertNotFound();
    config(['saas.provisional_statement.enabled' => true]);

    $this->actingAs($op)->get('/gestionale/rendiconto-provvisorio')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/RendicontoProvvisorio')
        ->where('status.year', 2026)->where('status.provisional.result', '400,00 €')->where('status.alerts.0.kind', 'surplus')
        ->has('snapshots', 5)->where('snapshotYear', 2026)->where('values.provisional_over_pct', 10)->where('canSettings', true));

    $values = ['provisional_alerts' => 1, 'provisional_over_pct' => 15, 'provisional_surplus_pct' => 300, 'provisional_min_months' => 3, 'provisional_snapshots' => 1];
    $this->actingAs($op)->put('/gestionale/rendiconto-provvisorio/impostazioni', $values)->assertRedirect()->assertSessionHas('success', 'Impostazioni salvate.');
    $this->actingAs($op)->get('/gestionale/rendiconto-provvisorio')->assertOk()->assertInertia(fn (Assert $page) => $page->where('values.provisional_over_pct', 15)->where('status.alerts', []));

    $csv = $this->actingAs($op)->get('/gestionale/rendiconto-provvisorio/esporta/2026')->assertOk()->getContent();
    expect((string) $csv)->toContain('"Anno fiscale";Mese;"Entrate del mese"')->toContain('2026;2026-04;0,00;600,00');
});
