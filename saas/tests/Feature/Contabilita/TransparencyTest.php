<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\PublicContributions;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Fiscal\TransparencyAddOnData;
use App\Modules\Contabilita\Fiscal\TransparencyService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Org\OrgFiscalRules;
use Inertia\Testing\AssertableInertia as Assert;

// Trasparenza dei contributi pubblici, L. 124/2017 (add-on Fiscale). Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2028-05-10 10:00:00'));
    config(['saas.transparency.enabled' => true]);
    $this->org = $this->createOrg('APS Prova');
});

/** Nel 2027 due contributi del Comune (6.000 € e 5.000 €), 1.000 € restituiti, e una donazione privata che non conta. */
function transparencyLedger(): string
{
    $cash = Account::query()->where('type', 'cash')->sole()->id;
    $other = Category::query()->where('kind', CategoryKind::OtherIncome)->sole()->id;
    $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
    app(TransparencyService::class)->saveCategories([$other]);
    $ledger = app(Ledger::class);
    $first = $ledger->recordIncome(new Income('2027-03-10', $cash, [new IncomeLine($other, 600_000, 'Comune di Prova, contributo centro estivo')], receipt: false))['transactions'][0];
    $ledger->recordIncome(new Income('2027-09-01', $cash, [new IncomeLine($other, 500_000, 'Comune di Prova, contributo festa')], receipt: false));
    $ledger->recordIncome(new Income('2027-10-01', $cash, [new IncomeLine($donation, 900_000, 'Donazione privata')], receipt: false));
    $ledger->recordExpense(new Expense('2027-11-02', $cash, $other, 100_000, description: 'Restituzione parte del contributo', refundOf: $first, reversal: true));

    return $other;
}

it('somma i contributi dell\'anno, avvisa prima della scadenza finché non sono pubblicati', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $t = app(TransparencyService::class);
        $other = transparencyLedger();
        $y = $t->year(2027);
        expect($y['total'])->toBe(1_000_000)->and($y['rows'])->toHaveCount(3)->and($y['must_publish'])->toBeTrue()
            ->and($y['due'])->toBe('2028-06-30')->and($y['published_on'])->toBeNull()
            ->and(collect($t->categories())->firstWhere('id', $other)['public'])->toBeTrue()
            ->and(app(PublicContributions::class)->enabled())->toBeTrue()->and(app(PublicContributions::class)->year(2027)['total'])->toBe(1_000_000);

        expect($t->alerts('2028-04-30'))->toBe([]);
        $alerts = $t->alerts('2028-05-10');
        expect($alerts)->toHaveCount(1)->and($alerts[0]['danger'])->toBeFalse()->and($alerts[0]['text'])->toContain('10.000,00 €')->toContain('30/06/2028');
        expect($t->alerts('2028-07-01')[0]['danger'])->toBeTrue();

        expect(fn () => $t->published(2027, '2028-06-01'))->toThrow(LedgerError::class, 'futura');
        $t->published(2027, '2028-05-09');
        expect($t->alerts('2028-05-10'))->toBe([])->and($t->year(2027)['published_on'])->toBe('2028-05-09');

        expect(fn () => $t->saveCategories(['00000000-0000-0000-0000-000000000000']))->toThrow(LedgerError::class, 'non trovata');
        $t->saveCategories([]);
        expect($t->year(2027)['total'])->toBe(0)->and($t->year(2027)['must_publish'])->toBeFalse();

        $data = app(TransparencyAddOnData::class);
        expect($data->count())->toBe(1)->and($data->purge())->toBe(1)->and($t->count())->toBe(0)
            ->and(array_map(static fn (object $o): string => $o::class, iterator_to_array(app()->tagged(AddOnData::TAG), false)))->toContain(TransparencyAddOnData::class);
    });
});

it('soglia e scadenza sono regole fiscali dell\'ente', function (): void {
    config(['saas.fiscal_rules.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        $t = app(TransparencyService::class);
        transparencyLedger();
        $rules = app(OrgFiscalRules::class);
        $rules->set(ContabilitaFiscalRules::TRANSPARENCY_THRESHOLD, 1_500_000, '2027-01-01');
        expect($t->year(2027)['must_publish'])->toBeFalse()->and($t->alerts('2028-05-10'))->toBe([]);

        $rules->set(ContabilitaFiscalRules::TRANSPARENCY_THRESHOLD, 500_000, '2027-06-01');
        $rules->set(ContabilitaFiscalRules::TRANSPARENCY_DUE_MONTH, 'febbraio', '2028-01-01');
        $rules->set(ContabilitaFiscalRules::TRANSPARENCY_DUE_DAY, 31, '2028-01-01');
        $y = $t->year(2027);
        expect($y['must_publish'])->toBeTrue()->and($y['due'])->toBe('2028-02-29')->and($t->alerts('2028-05-10')[0]['danger'])->toBeTrue();
    });
});

it('le pagine: spente 404; accese mostrano i contributi, salvano e scaricano il CSV', function (): void {
    $op = $this->createUser('tesoriere@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);
    $other = $this->orgContext()->run($this->org->id, static fn (): string => transparencyLedger());

    config(['saas.transparency.enabled' => false]);
    $this->actingAs($op)->get('/gestionale/trasparenza')->assertNotFound();
    config(['saas.transparency.enabled' => true]);

    $this->actingAs($op)->get('/gestionale/trasparenza')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/Trasparenza')
        ->where('year', 2027)->has('rows', 3)->where('total', '10.000,00 €')->where('threshold', '10.000,00 €')->where('mustPublish', true)
        ->where('due', '30/06/2028')->where('publishedOn', null)->where('canEdit', true));

    $this->actingAs($op)->put('/gestionale/trasparenza/2027/pubblicazione', ['published_on' => '2028-05-01'])->assertSessionHas('success', 'Pubblicazione segnata.');
    $this->actingAs($op)->put('/gestionale/trasparenza/2027/pubblicazione', ['published_on' => 'ieri'])->assertSessionHas('error');
    $this->actingAs($op)->put('/gestionale/trasparenza/voci', ['ids' => [$other]])->assertSessionHas('success');

    $csv = (string) $this->actingAs($op)->get('/gestionale/trasparenza/2027/esporta')->assertOk()->getContent();
    expect($csv)->toContain('"Comune di Prova, contributo centro estivo";6000,00')->toContain('-1000,00')->not->toContain('Donazione privata');
});
