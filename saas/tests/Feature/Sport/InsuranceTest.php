<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Models\Person;
use App\Modules\Sport\Services\InsuranceService;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

// Assicurazioni dei volontari (add-on Sport). Dati inventati.

/** @param  array<string, list<string>>  $byOrg */
function insPackages(array $byOrg): void
{
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($byOrg) implements Entitlements
    {
        /** @param  array<string, list<string>>  $byOrg */
        public function __construct(private array $byOrg) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, array_fill_keys($this->byOrg[$orgId] ?? [], []), null, null, 'media');
        }
    });
}

beforeEach(function (): void {
    config(['saas.sport.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    insPackages([$this->alfa->id => ['sport'], $this->beta->id => ['sport']]);
    $this->volunteer = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'volunteer', 'first_name' => 'Vera', 'last_name' => 'Volontaria'])->id);
    $this->guardian = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'guardian', 'first_name' => 'Tina', 'last_name' => 'Tutrice'])->id);
});

/** @return array<string, string> */
function policyForm(string $person, array $extra = []): array
{
    return $extra + ['person_id' => $person, 'company' => 'Assicurazioni Prova', 'policy_no' => 'P-1', 'valid_from' => '2020-01-01', 'valid_to' => '2099-12-31'];
}

it('senza pacchetto la pagina non esiste', function (): void {
    insPackages([$this->alfa->id => []]);
    $this->actingAs($this->anna)->get('/gestionale/sport/assicurazioni')->assertNotFound();
});

it('il registro mostra i volontari senza polizza come scoperti', function (): void {
    $this->actingAs($this->anna)->get('/gestionale/sport/assicurazioni')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Sport/Assicurazioni')->has('rows', 1)->where('rows.0.name', 'Volontaria Vera')->where('rows.0.status', 'none')->where('counts.none', 1));
});

it('registra una polizza e il volontario risulta in regola', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/assicurazioni', policyForm($this->volunteer))->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/assicurazioni')->assertInertia(fn (Assert $page) => $page
        ->where('rows.0.status', 'valid')->where('rows.0.policy.company', 'Assicurazioni Prova')->where('counts.valid', 1));
});

it('rifiuta una polizza per un tutore, senza compagnia o con le date al contrario', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/assicurazioni', policyForm($this->guardian))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/sport/assicurazioni', policyForm($this->volunteer, ['valid_from' => '2026-05-01', 'valid_to' => '2026-04-01']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post('/gestionale/sport/assicurazioni', policyForm($this->volunteer, ['company' => '   ']))->assertSessionHasErrors();
});

it('toglie una polizza', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/assicurazioni', policyForm($this->volunteer))->assertRedirect();
    $id = $this->orgContext()->run($this->alfa->id, fn (): string => app(InsuranceService::class)->register()[0]['policy']['id'] ?? '');
    $this->actingAs($this->anna)->post("/gestionale/sport/assicurazioni/{$id}/togli")->assertRedirect();
    expect($this->orgContext()->run($this->alfa->id, fn (): string => app(InsuranceService::class)->register()[0]['status']))->toBe('none');
});

it('le polizze di un\'associazione non si vedono nell\'altra', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/assicurazioni', policyForm($this->volunteer))->assertRedirect();
    expect($this->orgContext()->run($this->beta->id, fn (): array => app(InsuranceService::class)->policies()))->toBe([]);
});

it('quando una persona è eliminata le sue polizze si cancellano', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/assicurazioni', policyForm($this->volunteer))->assertRedirect();
    $this->orgContext()->run($this->alfa->id, function (): void {
        Event::dispatch(new PersonDeleted($this->volunteer, 'Vera Volontaria'));
        expect(app(InsuranceService::class)->policies())->toBe([]);
    });
});
