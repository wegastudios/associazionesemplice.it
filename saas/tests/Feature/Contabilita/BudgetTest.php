<?php

declare(strict_types=1);

use App\Modules\Contabilita\Budget\BudgetAddOnData;
use App\Modules\Contabilita\Budget\BudgetService;
use App\Modules\Contabilita\Budget\ManagementReport;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\BudgetRules;
use App\Modules\Core\Contracts\OrgRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Bilancio preventivo e report di gestione (add-on Tesoreria, dal plugin Budget e ReportService). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-06-15 10:00:00'));
    config(['saas.budget.enabled' => true]);
    $this->org = $this->createOrg('Circolo Preventivi');
});

/** @return array{cash: string, cat: Closure(CategoryKind): string} */
function budgetSetup(): array
{
    return [
        'cash' => Account::query()->where('type', 'cash')->sole()->id,
        'cat' => static fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id,
    ];
}

it('preventivo: voci, confronto con la prima nota (storni tolti dall\'entrata), stati e totali', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        ['cash' => $cash, 'cat' => $cat] = budgetSetup();
        $s = app(BudgetService::class);
        $ledger = app(Ledger::class);

        $id = $s->save(null, 2026, '', '');
        expect($s->get($id))->toMatchArray(['year' => 2026, 'title' => 'Preventivo 2026', 'status' => 'draft', 'closed' => false])
            ->and(fn () => $s->save(null, 2026, 'Doppio', ''))->toThrow(LedgerError::class, 'Esiste già un preventivo per l\'anno fiscale 2026.');

        expect($s->setLines($id, [$cat(CategoryKind::Membership) => '1.000,00', $cat(CategoryKind::GeneralCost) => '500,00', $cat(CategoryKind::ActivityCost) => '', $cat(CategoryKind::Adjustment) => '99,00'],
            [$cat(CategoryKind::GeneralCost) => 'Affitto della sede']))->toBe(2)
            ->and(fn () => $s->setLines($id, [$cat(CategoryKind::Donation) => 'boh']))->toThrow(LedgerError::class, 'Importo non valido per «');

        $ledger->recordIncome(new Income('2026-03-01', $cash, [new IncomeLine($cat(CategoryKind::Membership), 120000)], receipt: false));
        $ledger->recordExpense(new Expense('2026-03-02', $cash, $cat(CategoryKind::Membership), 30000, description: 'Quota restituita', reversal: true));
        $ledger->recordExpense(new Expense('2026-04-01', $cash, $cat(CategoryKind::GeneralCost), 46000, description: 'Affitto'));
        $ledger->recordExpense(new Expense('2026-04-02', $cash, $cat(CategoryKind::ActivityCost), 2000, description: 'Materiali'));
        // Fuori dall'anno fiscale: non conta.
        $ledger->recordIncome(new Income('2025-12-10', $cash, [new IncomeLine($cat(CategoryKind::Membership), 5000)], receipt: false));

        $cmp = $s->compare($id);
        $byName = array_column($cmp['rows'], null, 'category_id');
        expect($byName[$cat(CategoryKind::Membership)])->toMatchArray(['planned' => 100000, 'actual' => 90000, 'diff' => -10000, 'percent' => 90, 'status' => BudgetRules::OK])
            ->and($byName[$cat(CategoryKind::GeneralCost)])->toMatchArray(['planned' => 50000, 'actual' => 46000, 'status' => BudgetRules::NEAR, 'notes' => 'Affitto della sede'])
            ->and($byName[$cat(CategoryKind::ActivityCost)])->toMatchArray(['planned' => 0, 'actual' => 2000, 'status' => BudgetRules::UNPLANNED])
            ->and($cmp['rows'][0]['type'])->toBe('income')
            ->and($cmp['totals'])->toMatchArray(['income_planned' => 100000, 'income_actual' => 90000, 'expense_planned' => 50000, 'expense_actual' => 48000, 'result_actual' => 42000]);

        // Approvato: voci ferme, non si elimina; riaperto torna in preparazione.
        expect(fn () => $s->approve($id, '2026-02-30', 'Assemblea'))->toThrow(LedgerError::class, 'Indica la data di approvazione.');
        $s->approve($id, '2026-02-20', 'Assemblea dei soci');
        expect($s->get($id))->toMatchArray(['status' => 'approved', 'approved_on' => '2026-02-20', 'approved_by' => 'Assemblea dei soci'])
            ->and(fn () => $s->setLines($id, []))->toThrow(LedgerError::class, 'Il preventivo è approvato: riaprilo per modificare le voci.')
            ->and(fn () => $s->delete($id))->toThrow(LedgerError::class, 'Un preventivo approvato non si elimina: riaprilo prima.')
            ->and(fn () => $s->save($id, 2027, '', ''))->toThrow(LedgerError::class, 'Un preventivo approvato non cambia anno: riaprilo prima.')
            ->and($s->overCount(2026))->toBe(1);
        $s->reopen($id);
        expect($s->get($id)['status'])->toBe('draft')->and($s->overCount(2026))->toBe(0)
            ->and(DB::table('audit.log')->whereIn('action', ['budget.created', 'budget.lines', 'budget.approved', 'budget.reopened'])->count())->toBe(4);
    });
});

it('copia dall\'anno fiscale prima, dal preventivo o dal consuntivo, con la variazione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        ['cash' => $cash, 'cat' => $cat] = budgetSetup();
        $s = app(BudgetService::class);
        app(FiscalYearService::class)->create(2025, '2025-01-01');
        app(Ledger::class)->recordExpense(new Expense('2025-05-01', $cash, $cat(CategoryKind::GeneralCost), 10000, description: 'Affitto'));
        $prev = $s->save(null, 2025, '', '');
        $s->setLines($prev, [$cat(CategoryKind::Donation) => '200,00']);
        $id = $s->save(null, 2026, '', '');

        expect($s->copyFromPrevious($id, 'actual', 10))->toBe(1)
            ->and($s->lines($id))->toBe([['category_id' => $cat(CategoryKind::GeneralCost), 'type' => 'expense', 'planned' => 11000, 'notes' => '']])
            ->and($s->copyFromPrevious($id, 'budget', -50))->toBe(1)
            ->and($s->lines($id)[0])->toMatchArray(['category_id' => $cat(CategoryKind::Donation), 'planned' => 10000]);
        $empty = $s->save(null, 2030, '', '');
        expect(fn () => $s->copyFromPrevious($empty, 'budget', 0))->toThrow(LedgerError::class, 'Non c\'è un preventivo per l\'anno fiscale 2029.')
            ->and(fn () => $s->copyFromPrevious($empty, 'actual', 0))->toThrow(LedgerError::class, 'L\'anno fiscale 2029 non ha voci da copiare.');
    });
});

it('anno fiscale chiuso: il preventivo non si tocca, nemmeno dal database; il ritiro dell\'add-on lo cancella', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        ['cat' => $cat] = budgetSetup();
        $s = app(BudgetService::class);
        $years = app(FiscalYearService::class);
        $years->create(2025, '2025-01-01');
        $id = $s->save(null, 2025, '', '');
        $s->setLines($id, [$cat(CategoryKind::Donation) => '200,00']);
        $years->close(2025);

        expect($s->get($id)['closed'])->toBeTrue()
            ->and(fn () => $s->setLines($id, []))->toThrow(LedgerError::class, 'L\'anno fiscale 2025 è chiuso: il suo preventivo non si modifica.')
            ->and(fn () => $s->delete($id))->toThrow(LedgerError::class, 'è chiuso')
            ->and(fn () => $s->save(null, 2025, '', ''))->toThrow(LedgerError::class, 'è chiuso')
            ->and(fn () => DB::transaction(fn () => DB::table('app.budget_lines')->where('budget_id', $id)->delete()))->toThrow(QueryException::class, 'è chiuso')
            ->and(fn () => DB::transaction(fn () => DB::table('app.budgets')->where('id', $id)->update(['title' => 'Cambiato'])))->toThrow(QueryException::class, 'è chiuso');

        $data = app(BudgetAddOnData::class);
        expect($data->count())->toBe(1)->and($data->purge())->toBe(2)->and($data->count())->toBe(0);
    });
});

it('report di gestione: disponibilità, attività come centri di costo, preventivo dell\'anno', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        ['cash' => $cash, 'cat' => $cat] = budgetSetup();
        $ledger = app(Ledger::class);
        $ledger->recordIncome(new Income('2026-03-01', $cash, [new IncomeLine($cat(CategoryKind::Donation), 50000)], receipt: false));
        $ledger->recordExpense(new Expense('2026-03-05', $cash, $cat(CategoryKind::GeneralCost), 80000, description: 'Affitto'));

        $r = app(ManagementReport::class);
        $liq = $r->liquidity();
        $year = $r->year(2026);
        expect($liq['accounts'][0]['cents'])->toBe(-30000)
            ->and($liq['funds'])->toBeNull() // fondi spenti: niente riga
            ->and($liq['available'])->toBe(-30000)
            ->and($year['centers'])->toBe([])
            ->and($year['general'])->toMatchArray(['income' => 50000, 'expense' => 80000, 'margin' => -30000])
            ->and($year['totals'])->toBe(['income' => 50000, 'expense' => 80000, 'result' => -30000])
            ->and($year['budget'])->toBeNull();
    });
});

it('le pagine: spente rispondono 404; accese mostrano elenco, confronto e report; il CSV ha le colonne del plugin', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);

    config(['saas.budget.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/preventivo')->assertNotFound();
    $this->actingAs($op)->get('/gestionale/report-di-gestione')->assertNotFound();
    config(['saas.budget.enabled' => true]);

    $this->actingAs($op)->get('/gestionale/preventivo')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/Preventivo')
        ->where('budgets', [])->where('nextYear', 2026)->where('canEdit', true)->has('categories', 7));
    $this->actingAs($op)->post('/gestionale/preventivo', ['year' => 2026, 'title' => 'Preventivo della stagione'])->assertRedirect();
    $id = $this->orgContext()->run($this->org->id, static fn (): mixed => DB::table('app.budgets')->value('id'));
    expect($id)->toBeString();
    $donation = $this->orgContext()->run($this->org->id, static fn (): string => Category::query()->where('kind', CategoryKind::Donation)->sole()->id);
    $this->actingAs($op)->put("/gestionale/preventivo/{$id}/voci", ['amounts' => [$donation => '300,00']])->assertRedirect()->assertSessionHas('success', 'Voci salvate.');

    $this->actingAs($op)->get("/gestionale/preventivo/{$id}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/Preventivo')
        ->where('budget.title', 'Preventivo della stagione')->where('budget.rows.0.planned', '300,00 €')->where('budget.planned.'.$donation.'.amount', '300,00'));
    $csv = $this->actingAs($op)->get("/gestionale/preventivo/{$id}/esporta")->assertOk()->getContent();
    expect((string) $csv)->toContain('Voce;Tipo;"Preventivo 2026";Consuntivo')->toContain('"Erogazione liberale";Entrata;300,00;0,00')->toContain('Risultato');

    $this->actingAs($op)->get('/gestionale/report-di-gestione')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/ReportGestione')
        ->where('year', 2026)->where('budget.approved', false)->has('liquidity.accounts', 1));
    $this->actingAs($op)->get('/gestionale/report-di-gestione/1999')->assertNotFound();
});
