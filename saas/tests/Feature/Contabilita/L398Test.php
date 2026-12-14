<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Fiscal\L398AddOnData;
use App\Modules\Contabilita\Fiscal\L398Service;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Rules\L398Rules;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Org\OrgFiscalRules;
use Inertia\Testing\AssertableInertia as Assert;

// Regime della L. 398/1991 (add-on Fiscale). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-05-20 10:00:00'));
    config(['saas.l398.enabled' => true]);
    $this->org = $this->createOrg('Polisportiva Prova');
});

/**
 * APS (non sportiva: la 398 non dipende dalla forma) con partita IVA, in 398 dal 1/2/2027. Donazioni come proventi commerciali generici, quote come sponsorizzazioni
 * (solo per la prova): gennaio 122 €, febbraio 1.220 €, marzo 610 € di sponsorizzazione, aprile restituiti 305 € di
 * febbraio, una spesa al 22% che non conta.
 */
function l398Ledger(): void
{
    $settings = app(OrgSettings::class);
    $settings->set('ente.vat', '12345678903');
    $settings->set('ente.kind', 'aps');
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $cat = static fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
    $l398 = app(L398Service::class);
    $l398->saveOption('2027-02-01');
    $l398->saveCategories([$cat(CategoryKind::Donation) => L398Rules::GENERAL, $cat(CategoryKind::Membership) => L398Rules::SPONSORSHIP]);
    $ledger = app(Ledger::class);
    $ledger->recordIncome(new Income('2027-01-10', $cash, [new IncomeLine($cat(CategoryKind::Donation), 12200, 'Bar', null, 22)], receipt: false));
    $feb = $ledger->recordIncome(new Income('2027-02-10', $cash, [new IncomeLine($cat(CategoryKind::Donation), 122000, 'Torneo', null, 22)], receipt: false))['transactions'][0];
    $ledger->recordIncome(new Income('2027-03-05', $cash, [new IncomeLine($cat(CategoryKind::Membership), 61000, 'Sponsor', null, 22)], receipt: false));
    $ledger->recordExpense(new Expense('2027-04-02', $cash, $cat(CategoryKind::Donation), 30500, description: 'Rimborso torneo', refundOf: $feb, reversal: true));
    $ledger->recordExpense(new Expense('2027-02-12', $cash, $cat(CategoryKind::GeneralCost), 24400, description: 'Palloni', vatRate: 22));
}

it('prospetto: proventi e IVA per tipo, senza detrazione forfettaria né reddito, trimestri e contatore', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        l398Ledger();
        $y = app(L398Service::class)->year(2027);

        expect($y['months'][0])->toMatchArray(['in_regime' => false, 'taxable' => 10000, 'vat' => 2200])
            ->and($y['months'][1])->toMatchArray(['in_regime' => true, 'taxable' => 100000, 'vat' => 22000])->and($y['months'][1])->not->toHaveKeys(['deduction', 'due'])
            ->and($y['months'][2]['kinds'])->toBe([L398Rules::SPONSORSHIP => ['taxable' => 50000, 'vat' => 11000]])
            ->and($y['months'][3])->toMatchArray(['taxable' => -25000, 'vat' => -5500])
            ->and($y['quarters'][0])->toMatchArray(['in_regime' => true, 'due' => '2027-05-17', 'ended' => true, 'paid_on' => null])
            ->and($y['quarters'][1]['ended'])->toBeFalse()
            ->and($y['proceeds'])->toBe(135000)
            ->and($y['counter'])->toBe(L398Rules::OK)
            ->and($y)->not->toHaveKeys(['income', 'capital_gains']);
    });
});

it('promemoria delle scadenze, versamento segnato, avvisi in Bacheca e ritiro dell\'add-on', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        l398Ledger();
        $l398 = app(L398Service::class);

        $alerts = $l398->alerts('2027-05-20');
        expect(array_column($alerts, 'kind'))->toBe(['payment'])->and($alerts[0]['danger'])->toBeTrue();
        $l398->paid(2027, 1, '2027-05-14');
        expect($l398->alerts('2027-05-20'))->toBe([])
            ->and($l398->year(2027)['quarters'][0]['paid_on'])->toBe('2027-05-14')
            ->and(fn () => $l398->paid(2027, 2, '2027-06-01'))->toThrow(LedgerError::class, 'futura')
            ->and(fn () => $l398->paid(2027, 5, null))->toThrow(LedgerError::class);

        $data = app(L398AddOnData::class);
        expect($data->count())->toBe(3)->and($data->purge())->toBe(3)->and($l398->since())->toBeNull()->and($l398->year(2027)['proceeds'])->toBe(0);
    });
});

it('per qualunque ente con la partita IVA, spento di partenza; il contatore avvisa vicino al limite', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $l398 = app(L398Service::class);
        expect($l398->eligible())->toBeFalse()->and($l398->since())->toBeNull()
            ->and(fn () => $l398->saveOption('2027-01-01'))->toThrow(LedgerError::class, 'serve la partita IVA');
        app(OrgSettings::class)->set('ente.vat', '12345678903');
        app(OrgSettings::class)->set('ente.kind', 'odv');
        expect($l398->eligible())->toBeTrue()->and($l398->since())->toBeNull();

        l398Ledger();
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
        app(Ledger::class)->recordIncome(new Income('2027-05-02', $cash, [new IncomeLine($donation, 44_000_000, 'Grande evento', null, 22)], receipt: false));
        // 362.005,74 € al netto dell'IVA: oltre i 300.000 €, avviso chiudibile per l'anno.
        $y = $l398->year(2027);
        expect($y['counter'])->toBe(L398Rules::NEAR)->and($y['crossed'])->toBeNull()->and($y['dismissed'])->toBeFalse();
        expect(array_column($l398->alerts('2027-05-20'), 'kind'))->toContain('near');
        $l398->dismissWarning(2027);
        expect(array_column($l398->alerts('2027-05-20'), 'kind'))->not->toContain('near')
            ->and($l398->dismissed(2027))->toBeTrue()->and($l398->dismissed(2028))->toBeFalse();

        // Altri 20.000 € netti: oltre i 380.000 €, l'avviso torna e non si chiude.
        app(Ledger::class)->recordIncome(new Income('2027-05-03', $cash, [new IncomeLine($donation, 2_440_000, 'Secondo evento', null, 22)], receipt: false));
        $alerts = $l398->alerts('2027-05-20');
        expect($l398->year(2027)['counter'])->toBe(L398Rules::CLOSE)
            ->and(array_column($alerts, 'kind'))->toContain('close')
            ->and(fn () => $l398->dismissWarning(2027))->toThrow(LedgerError::class, 'dai 380.000 €');

        expect(fn () => $l398->saveCategories(['00000000-0000-0000-0000-000000000000' => 'general']))->toThrow(LedgerError::class, 'non trovata')
            ->and(fn () => $l398->saveCategories([$donation => 'altro']))->toThrow(LedgerError::class, 'non valido');
    });
});

it('le pagine: spente 404; accese mostrano il prospetto, salvano e scaricano il CSV', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, static fn () => l398Ledger());

    config(['saas.l398.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/legge-398')->assertNotFound();
    config(['saas.l398.enabled' => true]);

    $this->actingAs($op)->get('/gestionale/legge-398?anno=2027')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/Regime398')
        ->where('eligible', true)->where('since', '2027-02-01')->where('year', 2027)->has('months', 12)->where('quarters.0.in_regime', true)->missing('income')->missing('gains')
        ->where('proceeds', '1.350,00 €')->where('counter', 'ok')->where('canEdit', true));

    $this->actingAs($op)->put('/gestionale/legge-398/2027/1/versamento', ['paid_on' => '2027-05-14'])->assertSessionHas('success', 'Versamento registrato.');
    $this->actingAs($op)->put('/gestionale/legge-398/2027/avviso')->assertSessionHas('error');
    $this->actingAs($op)->put('/gestionale/legge-398/opzione', ['since' => 'ieri'])->assertSessionHas('error');

    $csv = (string) $this->actingAs($op)->get('/gestionale/legge-398/2027/esporta')->assertOk()->getContent();
    expect($csv)->toContain('Mese;"Tipo di provento"')->toContain('2027-02;"Provento commerciale";1000,00;220,00;sì')->not->toContain('Detrazione');
});

it('limite e soglie degli avvisi sono regole fiscali dell\'ente, per anno solare', function (): void {
    config(['saas.fiscal_rules.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        $l398 = app(L398Service::class);
        app(OrgSettings::class)->set('ente.vat', '12345678903');
        l398Ledger();
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
        // 200.000 € netti nel 2027: sotto le soglie di partenza.
        app(Ledger::class)->recordIncome(new Income('2027-05-02', $cash, [new IncomeLine($donation, 24_400_000, 'Evento', null, 22)], receipt: false));
        expect($l398->year(2027)['counter'])->toBe(L398Rules::OK)->and($l398->limits(2027))->toBe(L398Rules::limits());

        // Il commercialista abbassa le soglie dal 2027: valgono per il 2027, non per il 2026.
        $rules = app(OrgFiscalRules::class);
        $rules->set(ContabilitaFiscalRules::L398_WARN, 15_000_000, '2027-01-01');
        $rules->set(ContabilitaFiscalRules::L398_FIXED, 18_000_000, '2027-01-01');
        expect($l398->year(2027)['counter'])->toBe(L398Rules::CLOSE)
            ->and($l398->limits(2026))->toBe(L398Rules::limits())
            ->and(collect($l398->alerts('2027-05-20'))->firstWhere('kind', 'close')['text'] ?? '')->toContain('passato i 180.000 €, il limite è 400.000 €');

        $rules->set(ContabilitaFiscalRules::L398_CAP, 19_000_000, '2027-06-01');
        expect($l398->year(2027)['counter'])->toBe(L398Rules::OVER)->and($l398->year(2027)['crossed'])->toBe('2027-05')
            ->and(fn () => $l398->dismissWarning(2027))->toThrow(LedgerError::class, 'dai 150.000 €');
    });
});
