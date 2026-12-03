<?php

declare(strict_types=1);

use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Advanced\DoubleEntryAddOnData;
use App\Modules\Contabilita\Contracts\AccountType;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\AccountService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use Inertia\Testing\AssertableInertia as Assert;

// Partita doppia (add-on Contabilità avanzata, fase F1). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-05-20 10:00:00'));
    config(['saas.double_entry.enabled' => true]);
    $this->org = $this->createOrg('Circolo Prova');
});

/**
 * Banca aperta con 1.000 €; quota di 30 € in cassa; donazione di 122 € con IVA al 22%; spesa di servizi di 244 € con
 * IVA dalla banca; storno di 61 € della donazione; prelievo di 50 € dalla banca alla cassa.
 *
 * @return array{cash: string, bank: string, donation: string}
 */
function deLedger(): array
{
    app(OrgSettings::class)->set('ente.vat', '12345678903');
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $bank = app(AccountService::class)->create('Conto corrente', AccountType::Bank, 100000)->id;
    $cat = static fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
    $ledger = app(Ledger::class);
    $ledger->recordIncome(new Income('2027-01-15', $cash, [new IncomeLine($cat(CategoryKind::Membership), 3000, 'Quota')], receipt: false));
    $don = $ledger->recordIncome(new Income('2027-02-10', $cash, [new IncomeLine($cat(CategoryKind::Donation), 12200, 'Cena', null, 22)], receipt: false))['transactions'][0];
    $ledger->recordExpense(new Expense('2027-03-01', $bank, $cat(CategoryKind::GeneralCost), 24400, description: 'Commercialista', vatRate: 22));
    $ledger->recordExpense(new Expense('2027-04-02', $cash, $cat(CategoryKind::Donation), 6100, description: 'Restituzione', refundOf: $don, reversal: true));
    $ledger->recordTransfer('2027-04-10', $bank, $cash, 5000, 'Prelievo');

    return ['cash' => $cash, 'bank' => $bank, 'donation' => $cat(CategoryKind::Donation)];
}

/** @return array<string, array{0: int, 1: int}> codice => [dare, avere] */
function deTotals(array $trial): array
{
    $out = [];
    foreach ($trial['rows'] as $r) {
        $out[$r['code']] = [$r['debit'], $r['credit']];
    }

    return $out;
}

it('scritture dalla prima nota: apertura, IVA, storno, giroconto; dare e avere coincidono', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        deLedger();
        $de = app(DoubleEntry::class);
        $journal = $de->journal(2027);

        expect(array_column($journal, 'source'))->toBe([DoubleEntry::OPENING, DoubleEntry::PRIMA_NOTA, DoubleEntry::PRIMA_NOTA, DoubleEntry::PRIMA_NOTA, DoubleEntry::PRIMA_NOTA, DoubleEntry::PRIMA_NOTA])
            ->and($journal[0]['lines'])->toBe([
                ['code' => ChartRules::BANK, 'debit' => 100000, 'credit' => 0, 'detail' => 'Conto corrente'],
                ['code' => ChartRules::OPENING, 'debit' => 0, 'credit' => 100000, 'detail' => ''],
            ])
            ->and(array_column($journal[2]['lines'], 'code'))->toBe([ChartRules::CASH, 'RG.A.R4', ChartRules::VAT_DEBT]);
        foreach ($journal as $e) {
            expect(array_sum(array_column($e['lines'], 'debit')))->toBe(array_sum(array_column($e['lines'], 'credit')));
        }

        $trial = $de->trialBalance(2027, $journal);
        $t = deTotals($trial);
        expect($trial['balanced'])->toBeTrue()
            ->and($t[ChartRules::CASH])->toBe([20200, 6100])
            ->and($t[ChartRules::BANK])->toBe([100000, 29400])
            ->and($t[ChartRules::VAT_DEBT])->toBe([1100, 2200])
            ->and($t[ChartRules::VAT_CREDIT])->toBe([4400, 0])
            ->and($t['RG.A.R4'])->toBe([5000, 10000])
            ->and($t['RG.A.R1'])->toBe([0, 3000])
            ->and($t['RG.E.C2'])->toBe([20000, 0])
            ->and($trial['result'])->toBe(-12000);

        $cash = $de->ledger(2027, ChartRules::CASH);
        expect(array_column($cash, 'balance'))->toBe([3000, 15200, 9100, 14100]);
    });
});

it('conti delle categorie e sottoconti: cambio, ritorno al conto di partenza, controlli, ritiro', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $ids = deLedger();
        $de = app(DoubleEntry::class);

        $sub = $de->addSubaccount('RG.C.R2', 'Cena sociale');
        expect($sub)->toBe('RG.C.R2.1')->and($de->addSubaccount('RG.C.R2', 'Lotteria'))->toBe('RG.C.R2.2')
            ->and($de->names())->toHaveKey('RG.C.R2.1');
        $de->saveCategories([$ids['donation'] => $sub]);
        $t = deTotals($de->trialBalance(2027));
        expect($t[$sub])->toBe([5000, 10000])->and($t)->not->toHaveKey('RG.A.R4');

        expect(fn () => $de->saveCategories([$ids['donation'] => ChartRules::CASH]))->toThrow(LedgerError::class, 'rendiconto gestionale')
            ->and(fn () => $de->saveCategories(['00000000-0000-0000-0000-000000000000' => 'RG.A.R1']))->toThrow(LedgerError::class, 'non trovata')
            ->and(fn () => $de->removeSubaccount($sub))->toThrow(LedgerError::class, 'legato')
            ->and(fn () => $de->addSubaccount('XX', 'Nome'))->toThrow(LedgerError::class);

        $de->saveCategories([$ids['donation'] => '']);
        expect(deTotals($de->trialBalance(2027)))->toHaveKey('RG.A.R4');
        $de->removeSubaccount($sub);

        $data = app(DoubleEntryAddOnData::class);
        expect($data->count())->toBe(1)->and($data->purge())->toBe(1)->and($de->count())->toBe(0);
    });
});

it('la pagina: spenta 404; accesa mostra giornale, verifica e mastrino, salva e scarica i CSV', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $ids = $this->orgContext()->run($this->org->id, static fn (): array => deLedger());

    config(['saas.double_entry.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/partita-doppia')->assertNotFound();
    config(['saas.double_entry.enabled' => true]);

    $this->actingAs($op)->get('/gestionale/partita-doppia?anno=2027&mese=2027-02&conto=SP.C.IV.3')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/PartitaDoppia')
        ->where('year', 2027)->has('journal', 1)->where('journal.0.n', 3)->where('trial.balanced', true)->where('trial.result', '-120,00 €')
        ->where('accountName', 'Danaro e valori in cassa')->has('ledger', 4)->where('ledger.3.balance', '141,00 €')->where('canEdit', true));

    $this->actingAs($op)->put('/gestionale/partita-doppia/conti', ['codes' => [$ids['donation'] => 'RG.C.R2']])->assertSessionHas('success');
    $this->actingAs($op)->post('/gestionale/partita-doppia/sottoconti', ['parent' => 'SP.C.IV.1', 'name' => 'Banca del paese'])->assertSessionHas('success', 'Sottoconto aggiunto.');
    $this->actingAs($op)->delete('/gestionale/partita-doppia/sottoconti/SP.C.IV.1.1')->assertSessionHas('success', 'Sottoconto tolto.');

    $csv = (string) $this->actingAs($op)->get('/gestionale/partita-doppia/2027/esporta/verifica')->assertOk()->getContent();
    expect($csv)->toContain('RG.C.R2')->toContain('1000,00');
    $this->actingAs($op)->get('/gestionale/partita-doppia/2027/esporta/giornale')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="libro-giornale-2027.csv"');
    $this->actingAs($op)->get('/gestionale/partita-doppia/2027/esporta/mastrino?conto=SP.C.IV.3')->assertOk();
    $this->actingAs($op)->get('/gestionale/partita-doppia/2027/esporta/mastrino?conto=NO')->assertNotFound();
    $this->actingAs($op)->get('/gestionale/partita-doppia/1999/esporta/giornale')->assertNotFound();
});
