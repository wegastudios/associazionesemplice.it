<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sport\Rules\SportCatalog;
use App\Modules\Sport\Services\SportCatalogService;
use Inertia\Testing\AssertableInertia as Assert;

// Discipline dell'add-on Sport: dati inventati; l'elenco è per associazione.

/** @param  array<string, list<string>>  $byOrg */
function sportPackages(array $byOrg): void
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
    sportPackages([$this->alfa->id => ['sport'], $this->beta->id => ['sport']]);
});

it('senza pacchetto la pagina non esiste', function (): void {
    sportPackages([$this->alfa->id => []]);
    $this->actingAs($this->anna)->get('/gestionale/sport/discipline')->assertNotFound();
});

it('parte dall\'elenco di base del CONI', function (): void {
    $this->actingAs($this->anna)->get('/gestionale/sport/discipline')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Sport/Discipline')->where('isDefault', true)->where('canEdit', true)->has('sports', count(SportCatalog::defaults())));
});

it('aggiunge e toglie sport e torna all\'elenco di base', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/discipline', ['text' => "Yoga dolce\nJudo"])->assertRedirect();
    $this->orgContext()->enter($this->alfa->id);
    $sports = app(SportCatalogService::class)->sports();
    expect($sports)->toContain('Yoga dolce', 'Judo')->and(count($sports))->toBe(count(SportCatalog::defaults()) + 1)
        ->and(app(SportCatalogService::class)->isDefault())->toBeFalse();

    $this->actingAs($this->anna)->post('/gestionale/sport/discipline/togli', ['sport' => 'Yoga dolce'])->assertRedirect();
    expect(app(SportCatalogService::class)->sports())->not->toContain('Yoga dolce');

    $this->actingAs($this->anna)->post('/gestionale/sport/discipline/base')->assertRedirect();
    expect(app(SportCatalogService::class)->isDefault())->toBeTrue();
});

it('l\'elenco di un\'associazione non si vede nell\'altra', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/discipline', ['text' => 'Sport segreto'])->assertRedirect();
    $this->orgContext()->enter($this->beta->id);
    expect(app(SportCatalogService::class)->sports())->not->toContain('Sport segreto')->and(app(SportCatalogService::class)->isDefault())->toBeTrue();
});

it('il menu mostra la voce Sport solo con l\'add-on', function (): void {
    $this->actingAs($this->anna)->get('/gestionale/soci')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('org.menu.0.href', '/gestionale/sport/discipline'));
    sportPackages([$this->alfa->id => []]);
    $this->actingAs($this->anna)->get('/gestionale/soci')->assertOk()->assertInertia(fn (Assert $page) => $page->where('org.menu', []));
});
