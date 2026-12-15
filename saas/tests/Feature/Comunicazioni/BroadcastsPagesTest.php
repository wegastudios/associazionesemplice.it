<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// Pagine delle comunicazioni a gruppi: dati inventati.

/** @param  array<string, list<string>>  $byOrg */
function commsPackages(array $byOrg): void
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
    config(['saas.communications.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    commsPackages([$this->alfa->id => ['communications']]);
});

it('senza pacchetto le pagine non esistono', function (): void {
    commsPackages([$this->alfa->id => []]);
    $this->actingAs($this->anna)->get('/gestionale/comunicazioni')->assertNotFound();
    $this->actingAs($this->anna)->post('/gestionale/comunicazioni', ['subject' => 'x', 'body' => 'y', 'audience' => 'all'])->assertNotFound();
});

it('mostra lo storico e avverte che mancano i contatti della segreteria', function (): void {
    $this->actingAs($this->anna)->get('/gestionale/comunicazioni')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Comunicazioni/Elenco')->where('contactsOk', false)->where('canEdit', true)->has('broadcasts', 0)->has('audiences'));
});

it('manda una comunicazione e ne mostra il dettaglio; senza contatti dà un errore e non parte nulla', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->alfa->id, function (): void {
        Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
    });

    $this->actingAs($this->anna)->post('/gestionale/comunicazioni', ['subject' => 'Avviso', 'body' => 'Ciao', 'audience' => 'without_rules'])->assertSessionHasErrors('broadcast');

    $this->orgContext()->run($this->alfa->id, function (): void {
        app(OrgSettings::class)->set('ente.email', 'segreteria@alfa.example');
        app(OrgSettings::class)->set('ente.phone', '06 1234567');
    });
    $response = $this->actingAs($this->anna)->post('/gestionale/comunicazioni', ['subject' => 'Avviso', 'body' => 'Ciao', 'audience' => 'without_rules']);
    $response->assertSessionHasNoErrors()->assertRedirect();
    $id = basename((string) $response->headers->get('Location'));

    $this->actingAs($this->anna)->get("/gestionale/comunicazioni/{$id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Comunicazioni/Dettaglio')->where('broadcast.total', 1)->where('broadcast.subject', 'Avviso')->has('recipients', 1)->where('recipients.0.name', 'Anna Rossi'));
    expect(BroadcastService::audienceLabels())->toHaveKey('active');
});

it('le email a gruppi sono solo avvisi di servizio: il gruppo «Tutte le persone» non c\'è nell\'elenco e non si accetta', function (): void {
    Queue::fake();
    expect(BroadcastService::emailAudiences())->not->toHaveKey('all')->toHaveKey('active')
        ->and(BroadcastService::audienceLabels())->toHaveKey('all'); // lo storico e gli SMS lo conoscono ancora
    $this->actingAs($this->anna)->post('/gestionale/comunicazioni', ['subject' => 'Avviso', 'body' => 'Ciao', 'audience' => 'all'])->assertSessionHasErrors('audience');
});

it('il Commercialista non vede le comunicazioni (come nel plugin); la segreteria sì', function (): void {
    $acc = $this->createUser('acc@example.com', twoFactor: true);
    $seg = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $acc, OrgRole::Accountant);
    $this->addOperator($this->alfa, $seg, OrgRole::Operator);

    foreach (['/gestionale/comunicazioni', '/gestionale/comunicazioni/sms', '/gestionale/comunicazioni/newsletter'] as $url) {
        $this->actingAs($acc)->get($url)->assertForbidden();
        $this->actingAs($seg)->get($url)->assertOk();
    }
    $this->actingAs($acc)->post('/gestionale/comunicazioni', ['subject' => 'x', 'body' => 'y', 'audience' => 'all'])->assertForbidden();
    $this->actingAs($acc)->get('/gestionale')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('org.menu', fn ($menu): bool => ! str_contains((string) json_encode($menu), '/gestionale/comunicazioni')));
});
