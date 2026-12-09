<?php

declare(strict_types=1);

use App\Modules\Contabilita\Advanced\AssetBook;
use App\Modules\Contabilita\Advanced\AssetRegister;
use App\Modules\Contabilita\Advanced\DoubleEntry;
use App\Modules\Contabilita\Advanced\DoubleEntryAddOnData;
use App\Modules\Contabilita\Contracts\AccountType;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Ledger\AccountService;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Org\OrgFiscalRules;
use Inertia\Testing\AssertableInertia as Assert;

// Partita doppia, fase F3: registro dei cespiti e ammortamenti. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-06-15 10:00:00'));
    config(['saas.double_entry.enabled' => true]);
    $this->org = $this->createOrg('Polisportiva Prova');
});

/** Banca con 5.000 €; furgone comprato il 1/3/2027 per 1.200 €. @return string la spesa del furgone */
function asLedger(): string
{
    $bank = app(AccountService::class)->create('Conto corrente', AccountType::Bank, 500000)->id;
    $cost = Category::query()->where('kind', CategoryKind::GeneralCost)->sole()->id;

    return app(Ledger::class)->recordExpense(new Expense('2027-03-01', $bank, $cost, 120000, description: 'Furgone'));
}

/** @return array<string, array{0: int, 1: int}> */
function asTotals(array $trial): array
{
    $out = [];
    foreach ($trial['rows'] as $r) {
        $out[$r['code']] = [$r['debit'], $r['credit']];
    }

    return $out;
}

it('acquisto sul conto del bene, quote di fine anno, apertura dei beni di prima, dismissione, anno dopo, anno chiuso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $tx = asLedger();
        $reg = app(AssetRegister::class);
        $de = app(DoubleEntry::class);

        $van = $reg->add('Furgone', 'vehicles', 2000, true, ChartRules::DEPRECIATION, $tx);
        $desk = $reg->add('Arredi della sede', 'furniture', 1200, false, ChartRules::DEPRECIATION, null, 50000, '2020-05-01', 30000);
        expect(fn () => $reg->add('Altro', 'vehicles', 2000, true, ChartRules::DEPRECIATION, $tx))->toThrow(LedgerError::class, 'già collegata')
            ->and(fn () => $reg->add('Nuovo', 'furniture', 1200, true, ChartRules::DEPRECIATION, null, 1000, '2027-02-01'))->toThrow(LedgerError::class, 'collega la spesa')
            ->and(fn () => $reg->add('Vecchio', 'furniture', 1200, true, ChartRules::DEPRECIATION, null, 1000, '2019-02-01', 2000))->toThrow(LedgerError::class, 'superare il costo')
            ->and(fn () => $reg->add('Vecchio', 'furniture', 1200, true, 'RG.A.R1', null, 1000, '2019-02-01'))->toThrow(LedgerError::class, 'conto di costo')
            ->and(fn () => $reg->add('Vecchio', 'furniture', 1200, true, ChartRules::DEPRECIATION, null, 1000, '2019-02-01', 0, 'a_caso'))->toThrow(LedgerError::class, 'piano di ammortamento')
            ->and($reg->linkable(2027))->toBe([]);

        $journal = $de->journal(2027);
        $buy = array_values(array_filter($journal, static fn (array $e): bool => $e['id'] === $tx))[0];
        expect(array_column($buy['lines'], 'code'))->toBe(['SP.B.II', ChartRules::BANK])
            ->and($journal[0]['lines'])->toContain(['code' => 'SP.B.II', 'debit' => 50000, 'credit' => 0, 'detail' => 'Arredi della sede'])
            ->and($journal[0]['lines'])->toContain(['code' => 'SP.B.II.F', 'debit' => 0, 'credit' => 30000, 'detail' => 'Arredi della sede']);

        $trial = $de->trialBalance(2027);
        $t = asTotals($trial);
        expect($trial['balanced'])->toBeTrue()
            ->and($t['SP.B.II'])->toBe([170000, 0])
            ->and($t['SP.B.II.F'])->toBe([0, 48000])
            ->and($t[ChartRules::DEPRECIATION])->toBe([18000, 0])
            ->and($t)->not->toHaveKey('RG.E.C2')
            ->and($trial['result'])->toBe(-18000);
        $register = array_column($reg->register(2027), null, 'name');
        expect($register['Furgone'])->toMatchArray(['quota' => 12000, 'fund' => 12000, 'residual' => 108000])
            ->and($register['Arredi della sede'])->toMatchArray(['quota' => 6000, 'fund' => 36000, 'residual' => 14000]);

        expect(fn () => $reg->dispose($desk, '2027-07-01'))->toThrow(LedgerError::class, 'futura');
        $reg->dispose($desk, '2027-06-01');
        $t = asTotals($de->trialBalance(2027));
        // Quota fino alla data (titolare 9/12/2026): 152 giorni su 365 di 60 € = 24,98 €, nella scrittura della dismissione.
        expect($t[ChartRules::DISPOSAL_LOSS])->toBe([17502, 0])
            ->and($t['SP.B.II'])->toBe([170000, 50000])
            ->and($t['SP.B.II.F'])->toBe([32498, 44498])
            ->and($t[ChartRules::DEPRECIATION])->toBe([14498, 0]);
        // Il residuo esce tra gli oneri, la vendita si scrive a mano.
        $disposal = array_values(array_filter($de->journal(2027), static fn (array $e): bool => str_starts_with($e['id'], 'dismissione-')))[0];
        expect(array_column($disposal['lines'], 'detail', 'code')[ChartRules::DISPOSAL_LOSS])->toBe('Valore residuo eliminato (vendita e plusvalenza a mano)')
            ->and($disposal['lines'][0])->toBe(['code' => ChartRules::DEPRECIATION, 'debit' => 2498, 'credit' => 0, 'detail' => 'Quota fino alla dismissione']);

        // Regola dell'ente spenta: niente quota nell'anno della dismissione, come prima.
        config(['saas.fiscal_rules.enabled' => true]);
        app(OrgFiscalRules::class)->set(ContabilitaFiscalRules::ASSET_DISPOSAL_QUOTA, false, '2027-01-01');
        expect(asTotals($de->trialBalance(2027))[ChartRules::DISPOSAL_LOSS])->toBe([20000, 0]);
        config(['saas.fiscal_rules.enabled' => false]);

        app(FiscalYearService::class)->yearFor('2028-01-10');
        $open = $de->journal(2028)[0]['lines'];
        expect($open)->toContain(['code' => 'SP.B.II', 'debit' => 120000, 'credit' => 0, 'detail' => ''])
            ->and($open)->toContain(['code' => 'SP.B.II.F', 'debit' => 0, 'credit' => 12000, 'detail' => ''])
            ->and(array_column($open, 'detail'))->not->toContain('Arredi della sede')
            ->and(app(AssetBook::class)->position(app(AssetBook::class)->assets()[1], 2028)['quota'])->toBe(24000);

        app(FiscalYearService::class)->close(2027, true);
        expect(fn () => $reg->remove($van))->toThrow(LedgerError::class, 'chiuso')
            ->and(fn () => $reg->dispose($desk, null))->toThrow(LedgerError::class, 'chiuso');

        $data = app(DoubleEntryAddOnData::class);
        expect($data->count())->toBe(3)->and($data->purge())->toBe(3)->and($reg->register(2027))->toBe([]);
    });
});

it('la pagina: registro, aggiunta dalla spesa, dismissione e tolto', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $tx = $this->orgContext()->run($this->org->id, static fn (): string => asLedger());

    $this->actingAs($op)->get('/gestionale/partita-doppia?anno=2027')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/PartitaDoppia')
        ->has('assetKinds', 10)->where('assetKinds.equipment.rate', '15,5%')->has('assets', 0)->has('linkable', 1));

    $this->actingAs($op)->post('/gestionale/partita-doppia/cespiti', ['name' => 'Furgone', 'kind' => 'vehicles', 'rate' => '20', 'half_first' => true, 'cost_code' => 'RG.A.C5', 'tx_id' => $tx])
        ->assertSessionHas('success', 'Bene aggiunto al registro dei cespiti.');
    $id = $this->orgContext()->run($this->org->id, static fn (): string => app(AssetRegister::class)->register(2027)[0]['id']);
    $this->actingAs($op)->get('/gestionale/partita-doppia?anno=2027')->assertInertia(fn (Assert $page) => $page->has('assets', 1)
        ->where('assets.0.quota', '120,00 €')->where('assets.0.rate', '20% (metà il primo anno)')->has('linkable', 0));

    $this->actingAs($op)->put('/gestionale/partita-doppia/cespiti/'.$id.'/dismissione', ['date' => '2027-06-01'])->assertSessionHas('success', 'Bene dismesso.');
    $this->actingAs($op)->put('/gestionale/partita-doppia/cespiti/'.$id.'/dismissione', ['date' => ''])->assertSessionHas('success', 'Dismissione tolta.');
    $this->actingAs($op)->delete('/gestionale/partita-doppia/cespiti/'.$id)->assertSessionHas('success', 'Bene tolto dal registro.');
});

it('beni di piccolo valore: fino alla soglia (di partenza 516,46 €) il costo va nell\'anno, la soglia la cambia l\'ente', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        asLedger();
        $bank = app(AccountService::class)->create('Cassa piccola', AccountType::Bank, 100000)->id;
        $cost = Category::query()->where('kind', CategoryKind::GeneralCost)->sole()->id;
        $chair = app(Ledger::class)->recordExpense(new Expense('2027-04-01', $bank, $cost, 51646, description: 'Sedia'));
        $reg = app(AssetRegister::class);

        expect($reg->smallThreshold())->toBe(51646)
            ->and(fn () => $reg->add('Sedia', 'furniture', 1200, true, ChartRules::DEPRECIATION, $chair))->toThrow(LedgerError::class, 'piccolo valore (fino a 516,46 €)');
        $reg->saveSmallThreshold(30000);
        expect($reg->smallThreshold())->toBe(30000)
            ->and($reg->add('Sedia', 'furniture', 1200, true, ChartRules::DEPRECIATION, $chair))->toBeString()
            ->and(fn () => $reg->saveSmallThreshold(-1))->toThrow(LedgerError::class, 'non valida');
        $reg->saveSmallThreshold(51646);
        expect($reg->smallThreshold())->toBe(51646);
    });
});

it('bene ricevuto in dono: al valore normale sul conto del bene, provento in A.R4, poi le quote come gli altri', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        asLedger();
        $reg = app(AssetRegister::class);
        $de = app(DoubleEntry::class);

        expect(fn () => $reg->add('Defibrillatore', 'equipment', 2000, true, ChartRules::DEPRECIATION, null, 150000, '2026-04-10', 0, 'straight', true))->toThrow(LedgerError::class, 'prima di usare il gestionale')
            ->and(fn () => $reg->add('Defibrillatore', 'equipment', 2000, true, ChartRules::DEPRECIATION, null, 0, '2027-04-10', 0, 'straight', true))->toThrow(LedgerError::class, 'valore normale');
        $reg->add('Defibrillatore', 'equipment', 2000, true, ChartRules::DEPRECIATION, null, 150000, '2027-04-10', 0, 'straight', true);

        $gift = array_values(array_filter($de->journal(2027), static fn (array $e): bool => str_starts_with($e['id'], 'dono-')))[0];
        expect($gift['date'])->toBe('2027-04-10')
            ->and($gift['lines'])->toBe([['code' => 'SP.B.II', 'debit' => 150000, 'credit' => 0, 'detail' => 'Defibrillatore'], ['code' => 'RG.A.R4', 'debit' => 0, 'credit' => 150000, 'detail' => 'Valore normale del bene']])
            ->and($de->trialBalance(2027)['balanced'])->toBeTrue();
        $row = array_column($reg->register(2027), null, 'name')['Defibrillatore'];
        expect($row)->toMatchArray(['donated' => true, 'linked' => false, 'quota' => 15000]);
    });
});
