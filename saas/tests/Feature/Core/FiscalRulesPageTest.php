<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\FiscalRule;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\FiscalRuleSet;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Org\DefaultFiscalRules;
use App\Modules\Core\Org\OrgFiscalRules;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Pagina «Regole fiscali» (titolare 9/12/2026): scelte dell'ente con «valido dal», chi e quando. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-03-10 10:00:00'));
    app()->instance('test.fiscal_rules_page', new readonly class implements FiscalRuleSet
    {
        public function rules(): array
        {
            return [
                new FiscalRule('prova.soglia', 'Prova', 'Soglia giornaliera', 'cents', 1000, 'Legge di prova, art. 1', 0, 100_000),
                new FiscalRule('prova.quota', 'Prova', 'Percentuale', 'bp', 5000, 'Legge di prova, art. 2', 0, 10_000),
                new FiscalRule('prova.acceso', 'Prova', 'Regime acceso', 'bool', false, 'Legge di prova, art. 3'),
                new FiscalRule('prova.voci', 'Prova', 'Figure', 'list', [['key' => 'altro', 'label' => 'Altro', 'active' => true]], 'Legge di prova, art. 4'),
                new FiscalRule('prova.tipo', 'Prova', 'Giorni per tipologia', 'days', 10, 'Legge di prova, art. 5', 0, 60, byKind: ['aps' => 20]),
            ];
        }
    });
    app()->tag(['test.fiscal_rules_page'], FiscalRuleSet::TAG);
    app()->forgetInstance(DefaultFiscalRules::class);
    app()->forgetInstance(OrgFiscalRules::class);
    $this->org = $this->createOrg('Circolo Regole');
});

it('vale il valore di legge finché l\'interruttore è spento; acceso vale la scelta più recente con «valido dal» non dopo il giorno', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $rules = app(OrgFiscalRules::class);
        expect(app(FiscalRules::class))->toBe($rules)
            ->and($rules->editable())->toBeFalse()
            ->and($rules->int('prova.soglia'))->toBe(1000);

        config(['saas.fiscal_rules.enabled' => true]);
        $rules->set('prova.soglia', 1500, '2027-01-01');
        $rules->set('prova.soglia', 2000, '2027-06-01');
        $rules->set('prova.acceso', true, '2026-01-01');

        expect($rules->int('prova.soglia', '2026-12-31'))->toBe(1000)
            ->and($rules->int('prova.soglia'))->toBe(1500)
            ->and($rules->int('prova.soglia', '2027-06-01'))->toBe(2000)
            ->and($rules->bool('prova.acceso'))->toBeTrue()
            ->and(fn () => $rules->set('prova.soglia', 200_000, '2027-01-01'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $rules->set('prova.acceso', 3, '2027-01-01'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $rules->set('prova.soglia', 10, '2027-02-30'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $rules->set('prova.non_esiste', 10, '2027-01-01'))->toThrow(InvalidArgumentException::class);

        // Stessa data: la scelta si sostituisce. Tolta, torna la precedente.
        $rules->set('prova.soglia', 1800, '2027-01-01');
        expect($rules->int('prova.soglia'))->toBe(1800)->and(DB::table('app.fiscal_rules')->count())->toBe(3);
        $rules->remove(collect($rules->choices())->firstWhere('valid_from', '2027-01-01')['id']);
        expect($rules->int('prova.soglia'))->toBe(1000)
            ->and(DB::table('audit.log')->where('action', 'like', 'fiscal_rule.%')->pluck('action')->countBy()->sortKeys()->all())
            ->toBe(['fiscal_rule.removed' => 1, 'fiscal_rule.set' => 4]);

        // Spento di nuovo: le scelte restano ma vale la legge.
        config(['saas.fiscal_rules.enabled' => false]);
        expect($rules->int('prova.soglia', '2027-06-01'))->toBe(1000);
    });
});

it('la pagina: spenta 404; la vede chi vede la contabilità, la cambiano titolare e commercialista, non l\'operatore', function (): void {
    $owner = $this->createUser('presidente@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $accountant = $this->createUser('commercialista@example.com', twoFactor: true);
    $this->addOperator($this->org, $accountant, OrgRole::Accountant);
    $operator = $this->createUser('segreteria@example.com', twoFactor: true);
    $this->addOperator($this->org, $operator, OrgRole::Operator);

    $this->actingAs($owner)->get('/gestionale/regole-fiscali')->assertNotFound();
    config(['saas.fiscal_rules.enabled' => true]);

    $this->actingAs($accountant)->post('/gestionale/regole-fiscali', ['key' => 'prova.soglia', 'value' => '12,50', 'valid_from' => '2027-01-01'])
        ->assertSessionHas('success', 'Regola salvata.');
    $this->actingAs($owner)->post('/gestionale/regole-fiscali', ['key' => 'prova.quota', 'value' => '3,5', 'valid_from' => '2027-04-01'])
        ->assertSessionHas('success');
    $this->actingAs($owner)->post('/gestionale/regole-fiscali', ['key' => 'prova.quota', 'value' => '120', 'valid_from' => '2027-04-01'])
        ->assertSessionHasErrors('value');
    $this->actingAs($operator)->post('/gestionale/regole-fiscali', ['key' => 'prova.soglia', 'value' => '1', 'valid_from' => '2027-01-01'])->assertForbidden();

    $this->actingAs($operator)->get('/gestionale/regole-fiscali')->assertOk()->assertInertia(fn (Assert $page) => $page->component('RegoleFiscali')
        ->where('canEdit', false)
        ->where('sections', fn ($sections): bool => collect($sections)->firstWhere('name', 'Prova') !== null)
    );
    $this->actingAs($accountant)->get('/gestionale/regole-fiscali')->assertOk()->assertInertia(function (Assert $page): void {
        $page->where('canEdit', true);
        $rules = collect(collect($page->toArray()['props']['sections'])->firstWhere('name', 'Prova')['rules'])->keyBy('key');
        expect($rules['prova.soglia']['current'])->toBe('12,50 €')
            ->and($rules['prova.soglia']['default'])->toBe('10,00 €')
            ->and($rules['prova.soglia']['history'][0]['by'])->not->toBe('')
            ->and($rules['prova.quota']['current'])->toBe('50%')
            ->and($rules['prova.quota']['history'][0])->toMatchArray(['value' => '3,5%', 'future' => true])
            ->and($rules['prova.acceso']['current'])->toBe('No');
    });

    $id = $this->orgContext()->run($this->org->id, static fn (): string => (string) DB::table('app.fiscal_rules')->where('key', 'prova.quota')->value('id'));
    $this->actingAs($operator)->delete("/gestionale/regole-fiscali/{$id}")->assertForbidden();
    $this->actingAs($owner)->delete("/gestionale/regole-fiscali/{$id}")->assertSessionHas('success');
    expect($this->orgContext()->run($this->org->id, static fn (): int => DB::table('app.fiscal_rules')->count()))->toBe(1);
});

it('elenco: voci aggiunte, rinominate e spente con «valido dal»; una voce salvata non si perde', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        config(['saas.fiscal_rules.enabled' => true]);
        $rules = app(OrgFiscalRules::class);
        $base = ['key' => 'altro', 'label' => 'Altro', 'active' => true];
        expect($rules->items('prova.voci'))->toBe([$base]);

        $rules->setItems('prova.voci', [$base, ['key' => '', 'label' => ' Custode ', 'active' => true]], '2027-02-01');
        $custode = $rules->items('prova.voci')[1];
        expect($custode['key'])->toMatch('/^ente_[a-z0-9]{16}$/')
            ->and($custode['label'])->toBe('Custode')
            ->and($rules->items('prova.voci', '2027-01-31'))->toBe([$base]);

        // Rinominata e spenta da aprile: la chiave resta, prima di aprile vale com'era.
        $rules->setItems('prova.voci', [$base, ['key' => $custode['key'], 'label' => 'Custode campo', 'active' => false]], '2027-04-01');
        expect($rules->items('prova.voci'))->toBe([$base, $custode])
            ->and($rules->items('prova.voci', '2027-04-01')[1])->toBe(['key' => $custode['key'], 'label' => 'Custode campo', 'active' => false])
            ->and($rules->itemLabels('prova.voci'))->toBe(['altro' => 'Altro', $custode['key'] => 'Custode campo']);

        $now = $rules->items('prova.voci', '2027-04-01');
        expect(fn () => $rules->setItems('prova.voci', [$base], '2027-05-01'))->toThrow(InvalidArgumentException::class, 'non si toglie')
            ->and(fn () => $rules->setItems('prova.voci', $now, '2027-03-01'))->toThrow(InvalidArgumentException::class, '01/04/2027')
            ->and(fn () => $rules->setItems('prova.voci', [...$now, ['key' => '', 'label' => 'ALTRO', 'active' => true]], '2027-05-01'))->toThrow(InvalidArgumentException::class, 'nome diverso')
            ->and(fn () => $rules->setItems('prova.voci', [...$now, ['key' => 'inventata', 'label' => 'X', 'active' => true]], '2027-05-01'))->toThrow(InvalidArgumentException::class, 'non trovata')
            ->and(fn () => $rules->setItems('prova.soglia', [], '2027-05-01'))->toThrow(InvalidArgumentException::class, 'non è un elenco')
            ->and(fn () => $rules->items('prova.soglia'))->toThrow(LogicException::class, 'di tipo cents');

        // Si toglie una scelta solo se le sue voci restano in un'altra.
        $ids = collect($rules->choices())->pluck('id', 'valid_from');
        $rules->remove($ids['2027-04-01']);
        expect($rules->items('prova.voci', '2027-04-01'))->toBe([$base, $custode])
            ->and(fn () => $rules->remove($ids['2027-02-01']))->toThrow(InvalidArgumentException::class, 'non ci sono altrove')
            ->and((string) DB::table('audit.log')->where('action', 'fiscal_rule.set')->get()->toJson())->not->toContain('Custode');

        // Interruttore spento: valgono le voci di partenza, i nomi dei dati registrati si leggono ancora.
        config(['saas.fiscal_rules.enabled' => false]);
        expect($rules->items('prova.voci'))->toBe([$base])
            ->and($rules->itemLabels('prova.voci'))->toHaveKey($custode['key'], 'Custode');
    });
});

it('elenco nella pagina: si salva, si rilegge con la chiave, il nome vuoto è un errore', function (): void {
    config(['saas.fiscal_rules.enabled' => true]);
    $owner = $this->createUser('presidente@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $base = ['key' => 'altro', 'label' => 'Altro', 'active' => true];

    $this->actingAs($owner)->post('/gestionale/regole-fiscali', ['key' => 'prova.voci', 'valid_from' => '2027-03-10', 'items' => [$base, ['key' => '', 'label' => '', 'active' => true]]])
        ->assertSessionHasErrors('items.1.label');
    $this->actingAs($owner)->post('/gestionale/regole-fiscali', ['key' => 'prova.voci', 'valid_from' => '2027-03-10', 'items' => [$base, ['key' => '', 'label' => 'Custode', 'active' => false]]])
        ->assertSessionHas('success', 'Regola salvata.');
    $this->actingAs($owner)->post('/gestionale/regole-fiscali', ['key' => 'prova.soglia', 'valid_from' => '2027-03-10', 'items' => []])->assertSessionHasErrors('value');

    $this->actingAs($owner)->get('/gestionale/regole-fiscali')->assertOk()->assertInertia(function (Assert $page): void {
        $rule = collect(collect($page->toArray()['props']['sections'])->firstWhere('name', 'Prova')['rules'])->firstWhere('key', 'prova.voci');
        expect($rule['current'])->toBe('Altro, Custode (spenta)')
            ->and($rule['default'])->toBe('Altro')
            ->and($rule['items'][1]['key'])->toStartWith('ente_');
    });
});

it('il valore di partenza può dipendere dalla tipologia dell\'ente; la scelta dell\'ente vale sempre di più', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $rules = app(OrgFiscalRules::class);
        expect($rules->int('prova.tipo'))->toBe(10);
        app(OrgSettings::class)->set('ente.kind', 'odv');
        expect($rules->int('prova.tipo'))->toBe(10);
        app(OrgSettings::class)->set('ente.kind', 'aps');
        expect($rules->int('prova.tipo'))->toBe(20);

        config(['saas.fiscal_rules.enabled' => true]);
        expect($rules->int('prova.tipo'))->toBe(20);
        $rules->set('prova.tipo', 30, '2027-01-01');
        expect($rules->int('prova.tipo'))->toBe(30)->and($rules->int('prova.tipo', '2026-12-31'))->toBe(20);
    });
    $owner = $this->createUser('presidente@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $this->actingAs($owner)->get('/gestionale/regole-fiscali')->assertOk()->assertInertia(function (Assert $page): void {
        $rule = collect(collect($page->toArray()['props']['sections'])->firstWhere('name', 'Prova')['rules'])->firstWhere('key', 'prova.tipo');
        expect($rule['default'])->toBe('20 giorni')->and($rule['current'])->toBe('30 giorni');
    });
    expect(fn () => new FiscalRule('prova.x', 'Prova', 'X', 'days', 10, 'N', 0, 60, byKind: ['aps' => 90]))->toThrow(InvalidArgumentException::class);
});
