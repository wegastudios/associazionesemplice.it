<?php

declare(strict_types=1);

use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Advanced\FinancialStatements;
use App\Modules\Contabilita\Advanced\StartBalances;
use App\Modules\Contabilita\Contracts\AccountType;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\AccountService;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Core\Contracts\OrgRole;
use Inertia\Testing\AssertableInertia as Assert;

// Partita doppia, fase F4: partenza, apertura dalla chiusura, fotografia dell'anno chiuso, Mod. A e B. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-12-20 10:00:00'));
    config(['saas.double_entry.enabled' => true]);
    $this->org = $this->createOrg('Associazione Prova');
});

/** Banca con 1.000 €; quote per 300 € in cassa; spesa di 100 € dalla banca; crediti 50 €, debiti 20 €, fondo di dotazione 100 €. */
function dyLedger(): void
{
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $bank = app(AccountService::class)->create('Conto corrente', AccountType::Bank, 100000)->id;
    $cat = static fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
    app(Ledger::class)->recordIncome(new Income('2027-03-01', $cash, [new IncomeLine($cat(CategoryKind::Membership), 30000, 'Quote')], receipt: false));
    app(Ledger::class)->recordExpense(new Expense('2027-04-01', $bank, $cat(CategoryKind::GeneralCost), 10000, description: 'Cancelleria'));
    app(StartBalances::class)->save(2027, [
        ['code' => 'SP.C.II.2', 'debit' => 5000, 'credit' => 0, 'detail' => 'Quote 2026 da incassare'],
        ['code' => 'SP.DB.12', 'debit' => 0, 'credit' => 2000, 'detail' => ''],
        ['code' => 'SP.PN.I', 'debit' => 0, 'credit' => 10000, 'detail' => ''],
    ]);
}

it('partenza, Mod. A e B, fotografia alla chiusura, apertura dell\'anno dopo, riapertura', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        dyLedger();
        $de = app(DoubleEntry::class);
        $fs = app(FinancialStatements::class);
        $start = app(StartBalances::class);

        expect(fn () => $start->save(2027, [['code' => ChartRules::CASH, 'debit' => 100, 'credit' => 0, 'detail' => '']]))->toThrow(LedgerError::class, 'porta già')
            ->and(fn () => $start->save(2027, [['code' => 'RG.A.R1', 'debit' => 100, 'credit' => 0, 'detail' => '']]))->toThrow(LedgerError::class, 'stato patrimoniale')
            ->and($de->startYear())->toBe(2027)
            ->and($de->journal(2027)[0]['lines'])->toContain(['code' => ChartRules::OPENING, 'debit' => 0, 'credit' => 93000, 'detail' => '']);

        $a = $fs->balanceSheet(2027);
        expect($a['total_assets'])->toBe(125000)->and($a['total_liabilities'])->toBe(125000)->and($a['has_previous'])->toBeFalse()
            ->and(array_column($a['liabilities'][0]['rows'], 'current', 'code'))->toBe(['SP.PN.I' => 10000, 'SP.PN.III.1' => 93000, 'SP.PN.IV' => 20000]);
        $b = $fs->operatingStatement(2027);
        expect($b['areas'][0]['revenues'])->toBe([['code' => 'RG.A.R1', 'name' => 'Proventi da quote associative e apporti dei fondatori', 'current' => 30000, 'previous' => null]])
            ->and($b['areas'][4]['result'])->toBe(-10000)
            ->and($b['result'])->toBe(20000);

        app(FiscalYearService::class)->close(2027, true);
        expect($de->snapshot(2027))->not->toBeNull()
            // Mod. A e B salvati così come sono nella fotografia: l'anno chiuso non è più una bozza.
            ->and($de->snapshotPayload(2027)['statements']['balance_sheet']['total_assets'] ?? null)->toBe(125000)
            // toEqual: il jsonb di Postgres riordina le chiavi, i valori restano gli stessi.
            ->and($fs->frozen(2027))->toBeTrue()->and($fs->balanceSheet(2027))->toEqual($a)
            ->and(app(StartBalances::class)->editable())->toBeFalse()
            ->and(fn () => $start->save(2027, []))->toThrow(LedgerError::class, 'chiuso');
        $membership = Category::query()->where('kind', CategoryKind::Membership)->sole()->id;
        $de->saveCategories([$membership => 'RG.A.R2']);
        expect($fs->operatingStatement(2027)['areas'][0]['revenues'][0]['code'])->toBe('RG.A.R1');

        app(FiscalYearService::class)->yearFor('2028-01-10');
        $open = $de->journal(2028)[0];
        expect($open['source'])->toBe(DoubleEntry::OPENING)
            // Il risultato del 2027 non va nelle riserve: resta da destinare finché l'assemblea decide.
            ->and($open['lines'])->toContain(['code' => ChartRules::OPENING, 'debit' => 0, 'credit' => 93000, 'detail' => ''])
            ->and($open['lines'])->toContain(['code' => ChartRules::PENDING_RESULT, 'debit' => 0, 'credit' => 20000, 'detail' => ''])
            ->and($open['lines'])->toContain(['code' => 'SP.C.II.2', 'debit' => 5000, 'credit' => 0, 'detail' => '']);
        $a = $fs->balanceSheet(2028);
        expect($a['has_previous'])->toBeTrue()->and($a['previous_assets'])->toBe(125000)->and($a['total_assets'])->toBe(125000)->and($a['total_liabilities'])->toBe(125000);
        expect(array_column($a['liabilities'][0]['rows'], 'current', 'code'))->toMatchArray(['SP.PN.III.1' => 93000, 'SP.PN.IV.P' => 20000]);

        app(FiscalYearService::class)->reopen(2027, 'Correzione di prova');
        expect($fs->operatingStatement(2027)['areas'][0]['revenues'][0]['code'])->toBe('RG.A.R2')->and($fs->frozen(2027))->toBeFalse();
    });
});

it('la pagina: Mod. A e B, partenza salvata, CSV', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, static fn () => dyLedger());

    $this->actingAs($op)->get('/gestionale/partita-doppia?anno=2027')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/PartitaDoppia')
        ->where('startYear', 2027)->where('startEditable', true)->has('startLines', 3)->where('startLines.0.debit', '50,00')
        ->where('balanceSheet.total_assets', '1.250,00 €')->where('balanceSheet.balanced', true)->where('operating.result', '200,00 €')->where('statementsFrozen', false));

    $this->actingAs($op)->put('/gestionale/partita-doppia/apertura', ['year' => 2027, 'lines' => [['code' => 'SP.DB.12', 'debit' => '', 'credit' => '20,00', 'detail' => '']]])
        ->assertSessionHas('success', 'Partenza della partita doppia salvata.');
    $csv = (string) $this->actingAs($op)->get('/gestionale/partita-doppia/2027/esporta/stato-patrimoniale')->assertOk()->getContent();
    expect($csv)->toContain('Totale attivo')->toContain('1200,00');
    $this->actingAs($op)->get('/gestionale/partita-doppia/2027/esporta/rendiconto-gestionale')->assertOk();
});
