<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Sport\Models\Payment;
use Inertia\Testing\AssertableInertia as Assert;

// Registro dei rimborsi forfettari ai volontari (add-on Sport). Dati inventati. Fuori dai calcoli; regole da far controllare ai consulenti.

beforeEach(function (): void {
    config(['saas.sport.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($this->alfa->id) implements Entitlements
    {
        public function __construct(private string $orgId) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, $orgId === $this->orgId ? ['sport' => []] : [], null, null, 'media');
        }
    });
    $this->volunteer = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'volunteer', 'first_name' => 'Vera', 'last_name' => 'Volontaria'])->id);
});

/** @return array<string, string> */
function reimbursementForm(string $person, array $extra = []): array
{
    return $extra + ['person_id' => $person, 'paid_on' => '2026-05-10', 'event_name' => 'Torneo di maggio', 'resolution' => 'Delibera del 02/05/2026', 'amount' => '30,00'];
}

it('registra un rimborso con evento e delibera e lo mostra', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/rimborsi', reimbursementForm($this->volunteer))->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/rimborsi?anno=2026')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Sport/Rimborsi')->has('rows', 1)->where('rows.0.person', 'Volontaria Vera')->where('rows.0.event_name', 'Torneo di maggio')
        ->where('rows.0.resolution', 'Delibera del 02/05/2026')->where('rows.0.amount_cents', 3000)->where('rows.0.over_cap', false));
});

it('avvisa se il mese supera il tetto ma non blocca', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/rimborsi', reimbursementForm($this->volunteer, ['amount' => '300']))->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/sport/rimborsi', reimbursementForm($this->volunteer, ['paid_on' => '2026-05-24', 'amount' => '150']))->assertSessionDoesntHaveErrors();
    // Altro mese: sotto il tetto.
    $this->actingAs($this->anna)->post('/gestionale/sport/rimborsi', reimbursementForm($this->volunteer, ['paid_on' => '2026-06-02', 'amount' => '50']))->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/rimborsi?anno=2026')->assertInertia(fn (Assert $page) => $page
        ->has('rows', 3)->where('rows.0.month_cents', 45_000)->where('rows.0.cap_cents', 40_000)->where('rows.0.over_cap', true)
        ->where('rows.1.over_cap', true)->where('rows.2.over_cap', false));
});

it('rifiuta dati sbagliati', function (): void {
    $url = '/gestionale/sport/rimborsi';
    $this->actingAs($this->anna)->post($url, reimbursementForm($this->volunteer, ['event_name' => '  ']))->assertSessionHasErrors();
    $this->actingAs($this->anna)->post($url, reimbursementForm($this->volunteer, ['amount' => '0']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post($url, reimbursementForm($this->volunteer, ['amount' => 'boh']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post($url, reimbursementForm($this->volunteer, ['paid_on' => '2026-02-30']))->assertSessionHasErrors();
});

it('non entra nei calcoli del lavoro sportivo e si può togliere', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/rimborsi', reimbursementForm($this->volunteer, ['amount' => '5000']))->assertRedirect();
    expect($this->orgContext()->run($this->alfa->id, fn (): int => Payment::query()->count()))->toBe(0);
    $this->actingAs($this->anna)->get('/gestionale/sport/lavoro?anno=2026')->assertInertia(fn (Assert $page) => $page->has('summary', 0));
    $id = $this->orgContext()->run($this->alfa->id, fn (): string => app(App\Modules\Sport\Services\ReimbursementService::class)->rows()[0]['id']);
    $this->actingAs($this->anna)->post("/gestionale/sport/rimborsi/{$id}/togli")->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/rimborsi?anno=2026')->assertInertia(fn (Assert $page) => $page->has('rows', 0));
});

it('senza pacchetto la pagina non esiste', function (): void {
    config(['saas.sport.enabled' => false]);
    $this->actingAs($this->anna)->get('/gestionale/sport/rimborsi')->assertNotFound();
});
