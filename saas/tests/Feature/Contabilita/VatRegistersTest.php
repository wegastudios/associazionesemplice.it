<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Fiscal\ReverseChargeYearClose;
use App\Modules\Contabilita\Fiscal\VatAddOnData;
use App\Modules\Contabilita\Fiscal\VatRegisters;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\VatRules;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Org\OrgFeatures;
use App\Modules\Core\Org\OrgFiscalRules;
use Inertia\Testing\AssertableInertia as Assert;

// Registri e liquidazione IVA (add-on Fiscale). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-04-10 10:00:00'));
    config(['saas.vat_registers.enabled' => true]);
    $this->org = $this->createOrg('Circolo con Partita IVA');
});

/**
 * Movimenti del 2027: a gennaio una fattura da 12.200 € al 22%, un incasso da 110 € al 10%, una spesa da 6.100 € al 22%
 * e una in reverse charge da 500 €; a febbraio la restituzione di metà dell'incasso al 10% e una spesa da 1.220 € al 22%.
 */
function vatLedger(): void
{
    app(OrgSettings::class)->set('ente.vat', '12345678903');
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $cat = static fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
    $ledger = app(Ledger::class);
    $ledger->recordIncome(new Income('2027-01-10', $cash, [new IncomeLine($cat(CategoryKind::Donation), 1220000, 'Fattura 1/2027', null, 22)], receipt: false, documentRef: 'FE n. 1/2027'));
    $fee = $ledger->recordIncome(new Income('2027-01-15', $cash, [new IncomeLine($cat(CategoryKind::Donation), 11000, 'Ingresso', null, 10)], receipt: false))['transactions'][0];
    $ledger->recordExpense(new Expense('2027-01-20', $cash, $cat(CategoryKind::GeneralCost), 610000, description: 'Attrezzatura', documentRef: 'Fatt. 45', vatRate: 22));
    $ledger->recordExpense(new Expense('2027-01-25', $cash, $cat(CategoryKind::GeneralCost), 50000, description: 'Pulizie', reverseCharge: true));
    $ledger->recordExpense(new Expense('2027-02-05', $cash, $cat(CategoryKind::Donation), 5500, description: 'Restituzione', refundOf: $fee, reversal: true));
    $ledger->recordExpense(new Expense('2027-02-10', $cash, $cat(CategoryKind::GeneralCost), 122000, description: 'Materiale', vatRate: 22));
    // Fuori dai registri: senza aliquota.
    $ledger->recordExpense(new Expense('2027-02-11', $cash, $cat(CategoryKind::GeneralCost), 30000, description: 'Affitto sede'));
}

it('registri dalla prima nota: vendite, corrispettivi per giorno, acquisti e reverse charge; lo storno prende l\'aliquota dell\'incasso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        vatLedger();
        $vat = app(VatRegisters::class);

        $jan = $vat->registers('2027-01-01', '2027-01-31');
        expect($jan['sales'])->toHaveCount(1)
            ->and($jan['sales'][0])->toMatchArray(['ref' => 'FE n. 1/2027', 'rate' => 22, 'taxable' => 1000000, 'vat' => 220000, 'total' => 1220000])
            ->and($jan['fees'])->toHaveCount(1)
            ->and($jan['fees'][0])->toMatchArray(['date' => '2027-01-15', 'rate' => 10, 'taxable' => 10000, 'vat' => 1000])
            ->and($jan['purchases'][0])->toMatchArray(['ref' => 'Fatt. 45', 'vat' => 110000])
            ->and($jan['reverse_charge'][0])->toMatchArray(['description' => 'Pulizie', 'total' => 50000, 'vat' => 0])
            ->and(VatRegisters::totals($jan))->toBe(['sales' => 220000, 'fees' => 1000, 'purchases' => 110000]);

        $feb = $vat->registers('2027-02-01', '2027-02-28');
        expect($feb['fees'][0])->toMatchArray(['rate' => 10, 'taxable' => -5000, 'vat' => -500, 'total' => -5500])
            ->and($feb['purchases'])->toHaveCount(1)
            ->and(VatRegisters::byRate($jan['sales']))->toBe([['rate' => 22, 'taxable' => 1000000, 'vat' => 220000, 'deductible' => 220000, 'total' => 1220000]]);
    });
});

it('IVA detraibile in parte: percentuale della spesa promiscua, pro-rata dell\'anno, parte non detraibile a costo in partita doppia', function (): void {
    config(['saas.double_entry.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        app(OrgSettings::class)->set('ente.vat', '12345678903');
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $cost = Category::query()->where('kind', CategoryKind::GeneralCost)->sole()->id;
        $ledger = app(Ledger::class);
        // 1.220 € al 22%: IVA 220 €, detraibile al 60% = 132 €.
        $tx = $ledger->recordExpense(new Expense('2027-01-20', $cash, $cost, 122000, description: 'Furgone usato anche per i corsi', vatRate: 22, vatDeductibleBp: 6000));
        $vat = app(VatRegisters::class);

        expect(fn () => $ledger->recordExpense(new Expense('2027-01-21', $cash, $cost, 10000, vatDeductibleBp: 5000)))->toThrow(LedgerError::class, 'solo per una spesa con l\'aliquota')
            ->and(fn () => $ledger->recordExpense(new Expense('2027-01-21', $cash, $cost, 10000, vatRate: 22, vatDeductibleBp: 12000)))->toThrow(LedgerError::class, 'tra 0% e 100%');

        $jan = $vat->registers('2027-01-01', '2027-01-31');
        expect($jan['purchases'][0])->toMatchArray(['vat' => 22000, 'deductible' => 13200])
            ->and(VatRegisters::totals($jan)['purchases'])->toBe(13200);

        // Pro-rata dell'anno al 50%: 132 € → 66 €.
        $vat->saveProrata(2027, 5000);
        expect($vat->year(2027)['prorata'])->toBe(5000)
            ->and(VatRegisters::totals($vat->registers('2027-01-01', '2027-01-31'))['purchases'])->toBe(6600)
            ->and(fn () => $vat->saveProrata(2027, 10001))->toThrow(LedgerError::class, 'tra 0% e 100%');

        $entry = array_values(array_filter(app(App\Modules\Contabilita\Advanced\DoubleEntry::class)->journal(2027), static fn (array $e): bool => $e['id'] === $tx))[0];
        $debits = array_sum(array_column($entry['lines'], 'debit'));
        $vatLine = array_values(array_filter($entry['lines'], static fn (array $l): bool => $l['detail'] === 'IVA'))[0];
        expect($vatLine['debit'])->toBe(6600)
            ->and($entry['lines'][0]['debit'])->toBe(122000 - 6600)
            ->and($debits)->toBe(array_sum(array_column($entry['lines'], 'credit')));

        $vat->saveProrata(2027, null);
        expect($vat->year(2027)['prorata'])->toBeNull();
    });
});

it('liquidazioni mensili: da versare, credito portato avanti, chiusura in ordine, riapertura solo dell\'ultima', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        vatLedger();
        $vat = app(VatRegisters::class);

        $rows = $vat->settlements(2027);
        expect(array_column($rows, 'status'))->toBe(['to_close', 'to_close', 'to_close', 'running', ...array_fill(0, 8, 'future')])
            ->and($rows[0]['settlement'])->toMatchArray(['debit' => 221000, 'credit' => 110000, 'payable' => 111000, 'carried_out' => 0])
            ->and($rows[1]['settlement'])->toMatchArray(['debit' => -500, 'credit' => 22000, 'payable' => 0, 'carried_out' => 22500])
            ->and($rows[2]['settlement'])->toMatchArray(['carried_in' => 22500, 'carried_out' => 22500]);

        expect(fn () => $vat->close(2027, '2027-02'))->toThrow(LedgerError::class, 'Chiudi prima la liquidazione di gennaio 2027')
            ->and(fn () => $vat->close(2027, '2027-04'))->toThrow(LedgerError::class);
        $vat->close(2027, '2027-01');
        $vat->close(2027, '2027-02');
        expect(fn () => $vat->close(2027, '2027-01'))->toThrow(LedgerError::class, 'già chiusa');

        // I numeri chiusi restano; un movimento cambiato dopo si segnala.
        app(OrgSettings::class)->set('ente.vat', '12345678903');
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        app(Ledger::class)->recordExpense(new Expense('2027-01-28', $cash, Category::query()->where('kind', CategoryKind::GeneralCost)->sole()->id, 12200, description: 'Dimenticata', vatRate: 22));
        $rows = $vat->settlements(2027);
        expect($rows[0]['status'])->toBe('closed')->and($rows[0]['settlement']['payable'])->toBe(111000)->and($rows[0]['changed'])->toBeTrue()
            ->and($rows[1]['changed'])->toBeFalse();

        expect(fn () => $vat->reopen(2027, '2027-01'))->toThrow(LedgerError::class, 'solo l\'ultima')
            ->and(fn () => $vat->saveYear(2027, VatRules::QUARTERLY, 0))->toThrow(LedgerError::class, 'già liquidazioni chiuse');
        $vat->reopen(2027, '2027-02');
        $vat->reopen(2027, '2027-01');
        $vat->saveYear(2027, VatRules::QUARTERLY, 0);
        $q = $vat->settlements(2027);
        expect(array_column(array_column($q, 'period'), 'key'))->toBe(['2027-T1', '2027-T2', '2027-T3', '2027-T4'])
            ->and($q[0]['status'])->toBe('to_close')
            ->and($q[0]['settlement'])->toMatchArray(['debit' => 220500, 'credit' => 134200, 'balance' => 86300, 'interest' => 0, 'payable' => 86300]);

        $data = app(VatAddOnData::class);
        $vat->close(2027, '2027-T1');
        expect($data->count())->toBe(2)->and($data->purge())->toBe(2)->and($vat->settlements(2027)[0]['status'])->toBe('to_close');
    });
});

it('credito di partenza dall\'anno prima, scadenze in Bacheca', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        vatLedger();
        $vat = app(VatRegisters::class);
        $vat->saveYear(2027, VatRules::MONTHLY, 150000);
        $rows = $vat->settlements(2027);
        expect($rows[0]['settlement'])->toMatchArray(['carried_in' => 150000, 'balance' => -39000, 'payable' => 0, 'carried_out' => 39000]);

        $vat->saveYear(2027, VatRules::MONTHLY, 0);
        // Il 10 aprile: gennaio, febbraio e marzo da chiudere (promemoria anche senza saldo a debito); il 2026 mai usato qui no.
        $alerts = $vat->alerts('2027-04-10');
        expect(array_column($alerts, 'label'))->toBe(['Gennaio 2027', 'Febbraio 2027', 'Marzo 2027'])
            ->and($alerts[0])->toBe(['label' => 'Gennaio 2027', 'due' => '2027-02-16', 'past' => true])->and($alerts[2]['past'])->toBeFalse();
        // Chiuso il periodo il promemoria sparisce: il versamento lo segue il commercialista (titolare 9/12/2026).
        $vat->close(2027, '2027-01');
        expect(array_column($vat->alerts('2027-04-10'), 'label'))->toBe(['Febbraio 2027', 'Marzo 2027']);

        // Regole fiscali (acceso): promemoria anticipato di 0 giorni, poi spento.
        config(['saas.fiscal_rules.enabled' => true]);
        $rules = app(OrgFiscalRules::class);
        $rules->set(ContabilitaFiscalRules::VAT_REMINDER_DAYS, 0, '2027-01-01');
        expect(array_column($vat->alerts('2027-04-10'), 'label'))->toBe(['Febbraio 2027']);
        $rules->set(ContabilitaFiscalRules::VAT_REMINDERS, false, '2027-04-01');
        expect($vat->alerts('2027-04-10'))->toBe([])->and(array_column($vat->alerts('2027-03-31'), 'label'))->toBe(['Febbraio 2027']);
        config(['saas.fiscal_rules.enabled' => false]);
        $vat->close(2027, '2027-02');
        $vat->close(2027, '2027-03');
        expect($vat->alerts('2027-04-10'))->toBe([]);
    });
});

it('le pagine: spente 404; accese mostrano liquidazioni e registri, chiudono e scaricano i CSV', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, static fn () => vatLedger());

    config(['saas.vat_registers.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/registri-iva')->assertNotFound();
    config(['saas.vat_registers.enabled' => true]);

    $this->actingAs($op)->get('/gestionale/registri-iva?anno=2027&periodo=2027-01')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/RegistriIva')
        ->where('hasVat', true)->where('year', 2027)->where('period', '2027-01')->where('regime', 'monthly')
        ->has('rows', 12)->where('rows.0.payable', '1.110,00 €')->where('rows.0.status', 'to_close')
        ->has('registers.sales.lines', 1)->where('registers.sales.lines.0.vat', '2.200,00 €')->has('registers.reverse_charge.lines', 1)->where('canEdit', true));

    $this->actingAs($op)->post('/gestionale/registri-iva/2027/2027-02/chiudi')->assertRedirect()->assertSessionHas('error');
    $this->actingAs($op)->post('/gestionale/registri-iva/2027/2027-01/chiudi')->assertRedirect()->assertSessionHas('success', 'Liquidazione chiusa.');
    $this->actingAs($op)->put('/gestionale/registri-iva/2027', ['regime' => 'quarterly', 'opening' => ''])->assertSessionHas('error');
    $this->actingAs($op)->put('/gestionale/registri-iva/2027/pro-rata', ['prorata' => '62,5'])->assertSessionHas('success', 'Pro-rata salvato.');
    $this->actingAs($op)->put('/gestionale/registri-iva/2027/pro-rata', ['prorata' => 'tanto'])->assertSessionHas('error');
    $this->actingAs($op)->put('/gestionale/registri-iva/2027/pro-rata', ['prorata' => ''])->assertSessionHas('success', 'Pro-rata tolto.');

    $csv = (string) $this->actingAs($op)->get('/gestionale/registri-iva/2027/esporta/liquidazioni')->assertOk()->getContent();
    expect($csv)->toContain('Periodo;Stato')->toContain('"Gennaio 2027";chiusa;2200,00;10,00;1100,00');
    $sales = (string) $this->actingAs($op)->get('/gestionale/registri-iva/2027/esporta/vendite?periodo=2027-01')->assertOk()->getContent();
    expect($sales)->toContain('10/01/2027;"FE n. 1/2027"')->toContain('22%;10000,00;2200,00;12200,00');
    $this->actingAs($op)->get('/gestionale/registri-iva/2027/esporta/altro')->assertNotFound();
});

it('senza partita IVA la pagina lo dice e la Bacheca tace', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(VatRegisters::class)->hasVat())->toBeFalse()->and(app(VatRegisters::class)->alerts())->toBe([]);
    });
});

it('alla chiusura dell\'anno ricorda di registrare a mano l\'IVA del reverse charge, senza bloccare (D3)', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $close = app(ReverseChargeYearClose::class);
        expect($close->notes(2027, '2027-01-01', '2027-12-31'))->toBe([]);
        vatLedger();
        expect($close->notes(2027, '2027-01-01', '2027-12-31'))->toHaveCount(1)
            ->and($close->notes(2027, '2027-01-01', '2027-12-31')[0])->toContain('c\'è 1 spesa in reverse charge')
            ->and($close->notes(2026, '2026-01-01', '2026-12-31'))->toBe([])
            ->and($close->blockers(2027))->toBe([]);
        config(['saas.vat_registers.enabled' => false]);
        app(OrgFeatures::class)->flush();
        expect($close->notes(2027, '2027-01-01', '2027-12-31'))->toBe([]);
    });
});

it('prima del primo movimento con IVA non c\'è niente da chiudere né da ricordare; con un credito di partenza sì', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(OrgSettings::class)->set('ente.vat', '12345678903');
        $vat = app(VatRegisters::class);
        $statuses = static fn (): array => array_slice(array_column($vat->settlements(2027), 'status'), 0, 4);
        // Nessun movimento con IVA: nessun promemoria.
        expect($statuses())->toBe(['unused', 'unused', 'unused', 'running'])->and($vat->alerts('2027-04-10'))->toBe([]);

        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $cost = Category::query()->where('kind', CategoryKind::GeneralCost)->sole()->id;
        $ledger = app(Ledger::class);
        $ledger->recordIncome(new Income('2027-01-05', $cash, [new IncomeLine(Category::query()->where('kind', CategoryKind::Donation)->sole()->id, 500000, 'Offerta')], receipt: false));
        expect($statuses())->toBe(['unused', 'unused', 'unused', 'running']); // senza aliquota non conta
        // Il primo è una spesa in reverse charge di marzo.
        $ledger->recordExpense(new Expense('2027-03-31', $cash, $cost, 50000, description: 'Pulizie', reverseCharge: true));
        expect($statuses())->toBe(['unused', 'unused', 'to_close', 'running'])
            ->and(array_column($vat->alerts('2027-04-10'), 'label'))->toBe(['Marzo 2027'])
            ->and(fn () => $vat->close(2027, '2027-01'))->toThrow(LedgerError::class, 'niente da chiudere');

        $vat->saveYear(2027, VatRules::MONTHLY, 10000);
        expect($statuses())->toBe(['to_close', 'to_close', 'to_close', 'running']);
        $vat->saveYear(2027, VatRules::MONTHLY, 0);

        // Marzo si chiude senza passare da gennaio, e gennaio e febbraio non tornano da chiudere.
        $vat->close(2027, '2027-03');
        expect($statuses())->toBe(['unused', 'unused', 'closed', 'running'])->and($vat->alerts('2027-04-10'))->toBe([]);
        // Aprile si chiude subito dopo marzo.
        $vat->close(2027, '2027-04', '2027-05-02');
        expect($vat->settlements(2027, '2027-05-02')[3]['status'])->toBe('closed');
    });
});
