<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Controllo unico degli add-on (piano del 2/12/2026, saas/docs/ADDON.md): una funzione con pacchetto lavora solo se è
 * accesa E il pacchetto è comprato (o accesa «anche fuori piano»); senza pacchetto vale solo l'interruttore. Rotte con
 * `addon:x` (404) e voci di menu dei moduli seguono la stessa regola. Dati inventati.
 */

/** @param  array<string, list<string>>  $packagesByOrg */
function fakePackages(array $packagesByOrg): void
{
    // Prima si dimenticano le copie per richiesta (anche il controllo degli add-on), poi si mette il finto: Entitlements è
    // «scoped», e dimenticarle dopo toglierebbe anche il finto.
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($packagesByOrg) implements Entitlements
    {
        /** @param  array<string, list<string>>  $byOrg */
        public function __construct(private array $byOrg) {}

        public function for(string $orgId): OrgEntitlements
        {
            $packages = array_fill_keys($this->byOrg[$orgId] ?? [], []);

            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, $packages, null, null, 'media');
        }
    });
}

function addOns(): AddOns
{
    return app(AddOns::class);
}

it('una funzione con pacchetto lavora solo accesa e comprata, o accesa anche fuori piano', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    $beta = $this->createOrg('Circolo Beta');
    config(['saas.communications.enabled' => true]);
    fakePackages([$alfa->id => ['communications'], $beta->id => []]);

    expect(addOns()->enabled(Feature::Communications, $alfa->id))->toBeTrue()
        ->and(addOns()->enabled(Feature::Communications, $beta->id))->toBeFalse()
        // Fuori da ogni associazione nessun pacchetto: spenta.
        ->and(addOns()->enabled(Feature::Communications))->toBeFalse();

    // Interruttore spento: spenta anche per chi ha il pacchetto.
    app(Features::class)->set($alfa->id, Feature::Communications, FeatureSetting::Off, null);
    expect(addOns()->enabled(Feature::Communications, $alfa->id))->toBeFalse();

    // «Accesa anche fuori piano» (associazione di prova): lavora senza pacchetto.
    app(Features::class)->set($beta->id, Feature::Communications, FeatureSetting::OnAnyPlan, null);
    expect(addOns()->enabled(Feature::Communications, $beta->id))->toBeTrue();

    // Con l'associazione corrente.
    $this->orgContext()->run($beta->id, fn () => expect(addOns()->enabled(Feature::Communications))->toBeTrue());
});

it('una funzione senza pacchetto segue solo il suo interruttore, come prima', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    fakePackages([$alfa->id => []]);

    config(['saas.ledger_attachments.enabled' => true]);
    expect(Feature::LedgerAttachments->package())->toBeNull()
        ->and(addOns()->enabled(Feature::LedgerAttachments, $alfa->id))->toBeTrue();
    config(['saas.ledger_attachments.enabled' => false]);
    expect(addOns()->enabled(Feature::LedgerAttachments, $alfa->id))->toBeFalse();
});

it('fondi e rimborsi ai volontari vanno con la Tesoreria, le spese ai fondi con il Fiscale', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    config(['saas.funds.enabled' => true, 'saas.volunteer_refunds.enabled' => true, 'saas.fund_watch.enabled' => true]);

    fakePackages([$alfa->id => ['treasury']]);
    expect(addOns()->enabled(Feature::Funds, $alfa->id))->toBeTrue()
        ->and(addOns()->enabled(Feature::VolunteerRefunds, $alfa->id))->toBeTrue()
        ->and(addOns()->enabled(Feature::FundWatch, $alfa->id))->toBeFalse();

    fakePackages([$alfa->id => ['treasury', 'fiscal']]);
    expect(addOns()->enabled(Feature::FundWatch, $alfa->id))->toBeTrue();

    fakePackages([$alfa->id => []]);
    expect(addOns()->enabled(Feature::Funds, $alfa->id))->toBeFalse();
});

it('un\'associazione senza abbonamento dal portale segue solo gli interruttori', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    config(['saas.funds.enabled' => true, 'saas.sport.enabled' => true]);
    app()->forgetScopedInstances();

    // Diritti veri dal database: nessun abbonamento ricevuto (rev 0).
    expect(app(Entitlements::class)->for($alfa->id)->rev)->toBe(0)
        ->and(addOns()->enabled(Feature::Funds, $alfa->id))->toBeTrue()
        ->and(addOns()->enabled(Feature::Sport, $alfa->id))->toBeTrue();
});

it('ogni add-on in costruzione ha il suo pacchetto e parte spento', function (): void {
    foreach ([Feature::Communications, Feature::AssociationLife, Feature::Sport, Feature::EInvoice, Feature::Site] as $feature) {
        expect($feature->package()?->value)->toBe($feature->value)
            ->and(app(Features::class)->globalDefault($feature))->toBeFalse();
    }
});

it('l\'Archivio documenti ha il suo pacchetto, parte spento e richiede la fattura elettronica', function (): void {
    expect(Feature::EInvoiceArchive->package()?->value)->toBe('einvoice_archive')
        ->and(Feature::EInvoiceArchive->requires())->toBe([Feature::EInvoice])
        ->and(app(Features::class)->globalDefault(Feature::EInvoiceArchive))->toBeFalse();
});

it('le rotte con addon:x rispondono 404 senza funzione o senza pacchetto', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    $anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($alfa, $anna, OrgRole::Owner);
    Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:sport'])->get('/gestionale/prova-addon', static fn (): string => 'ok');

    config(['saas.sport.enabled' => true]);
    fakePackages([$alfa->id => []]);
    $this->actingAs($anna)->get('/gestionale/prova-addon')->assertNotFound();

    fakePackages([$alfa->id => ['sport']]);
    $this->actingAs($anna)->get('/gestionale/prova-addon')->assertOk();

    config(['saas.sport.enabled' => false]);
    fakePackages([$alfa->id => ['sport']]);
    $this->actingAs($anna)->get('/gestionale/prova-addon')->assertNotFound();
});

it('le voci di menu dei moduli compaiono solo con il permesso e l\'add-on attivo', function (): void {
    $alfa = $this->createOrg('Polisportiva Alfa');
    $anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($alfa, $anna, OrgRole::Owner);
    app()->instance('prova.menu', new readonly class implements MenuSection
    {
        public function links(): array
        {
            return [
                new MenuLink('Vita associativa', '/gestionale/assemblee', 'Assemblee', 'Vote', Ability::ViewPeople, Feature::AssociationLife),
                new MenuLink('Vita associativa', '/gestionale/assemblee/nuova', 'Nuova assemblea', 'Vote', Ability::ViewPeople, Feature::AssociationLife, create: true, hint: 'Convocazione e deleghe'),
            ];
        }
    });
    app()->tag(['prova.menu'], MenuSection::TAG);
    config(['saas.association_life.enabled' => true]);

    fakePackages([$alfa->id => []]);
    $this->actingAs($anna)->get('/gestionale/soci')->assertOk()->assertInertia(fn (Assert $page) => $page->where('org.menu', []));

    fakePackages([$alfa->id => ['association_life']]);
    $this->actingAs($anna)->get('/gestionale/soci')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('org.menu', function ($menu): bool { // le voci finte della prova più quelle vere del modulo
            $m = collect($menu);

            return $m->firstWhere('href', '/gestionale/assemblee')['group'] === 'Vita associativa'
                && $m->firstWhere('href', '/gestionale/assemblee/nuova')['create'] === true
                && $m->firstWhere('href', '/gestionale/vita-associativa/verbali') !== null;
        })
        ->where('org.features', fn ($f): bool => in_array('association_life', collect($f)->all(), true)));
});

it('una voce di menu rifiuta icone non previste e indirizzi fuori dal gestionale', function (): void {
    expect(fn () => new MenuLink('Prova', '/gestionale/x', 'X', 'Rocket'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new MenuLink('Prova', '/area/x', 'X', 'Vote'))->toThrow(InvalidArgumentException::class);
});
