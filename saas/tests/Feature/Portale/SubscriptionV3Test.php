<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Portale\Entitlements\PortalSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/PortalHelpers.php';

/*
 * Contratto v3 (2/12/2026): abbonamento a righe (piano, add-on, ricariche) con inizio, fine e ritiro; i diritti vengono
 * dalle righe in corso e ogni notte si ricalcolano; «il nome è libero?» tiene il nome per l'ordine. Dati inventati.
 */

beforeEach(function (): void {
    Notification::fake();
    $this->portal = fakePortal();
    $this->orgId = (string) $this->postJson('/api/portale/v1/orgs', ['token' => portalToken($this->portal, 'provision', [
        'ref' => 'sub_v3',
        'org' => ['name' => 'Polisportiva Alfa', 'slug' => 'polisportiva-alfa'],
        'owner' => ['email' => 'titolare@example.com', 'name' => 'Anna Rossi'],
    ])])->json('org_id');
    $this->putV3 = fn (array $claims) => $this->putJson("/api/portale/v3/orgs/{$this->orgId}/subscription", ['token' => portalToken($this->portal, 'subscription_v3', $claims)]);
});

/** @param  list<array<string, mixed>>  $lines */
function v3Claims(string $orgId, int $rev, array $lines): array
{
    return ['sub' => $orgId, 'ref' => 'sub_v3', 'rev' => $rev, 'status' => 'active', 'until' => now()->addMonth()->toDateString(), 'trial_ends' => null,
        'members' => 150, 'partner' => null, 'bundle' => null, 'lines' => $lines];
}

/** @return array<string, mixed> */
function v3Line(string $id, string $kind, string $code, array $extra = []): array
{
    return $extra + ['id' => $id, 'kind' => $kind, 'code' => $code, 'version' => 1, 'qty' => 1, 'period' => $kind === 'recharge' ? null : 'month',
        'net_cents' => 1000, 'starts_on' => now()->subDays(3)->toDateString(), 'ends_on' => now()->addDays(27)->toDateString(), 'retired_on' => null,
        'for' => $kind === 'recharge' ? 'einvoice' : null];
}

it('ricava i diritti dalle righe in corso e salva la foto con le righe e le ricariche', function (): void {
    ($this->putV3)(v3Claims($this->orgId, 1, [
        v3Line('l1', 'plan', 'gestionale'),
        v3Line('l2', 'addon', 'member_area'),
        v3Line('l3', 'addon', 'site', ['qty' => 2]),
        // Add-on non ancora iniziato: non conta.
        v3Line('l4', 'addon', 'communications', ['starts_on' => now()->addDays(2)->toDateString()]),
        v3Line('r1', 'recharge', 'einvoice_recharge_50', ['qty' => 50, 'starts_on' => now()->toDateString(), 'ends_on' => now()->addYear()->toDateString()]),
    ]))->assertOk()->assertExactJson(['org_id' => $this->orgId, 'rev' => 1, 'plan' => 'gestionale', 'plan_version' => 1]);

    $e = app(Entitlements::class)->for($this->orgId);
    expect($e->has(Package::MemberArea))->toBeTrue()
        ->and($e->limit(Package::Site, 'sites'))->toBe(2)
        ->and($e->has(Package::Communications))->toBeFalse();

    $snapshot = json_decode((string) DB::table('core.org_subscriptions')->where('org_id', $this->orgId)->value('snapshot'), true);
    expect($snapshot['v'])->toBe(3)
        ->and($snapshot['lines'])->toHaveCount(5)
        ->and($snapshot['recharges'][0]['qty'])->toBe(50);
});

it('un add-on ritirato smette di lavorare il giorno dopo l\'ultimo pagato, anche senza invii del portale', function (): void {
    ($this->putV3)(v3Claims($this->orgId, 1, [
        v3Line('l1', 'plan', 'gestionale'),
        v3Line('l2', 'addon', 'member_area', ['retired_on' => now()->toDateString()]),
    ]))->assertOk();
    expect(app(Entitlements::class)->for($this->orgId)->has(Package::MemberArea))->toBeTrue();

    $this->travel(2)->days();
    expect(app(PortalSync::class)->refreshLines($this->orgId))->toBeTrue();
    app()->forgetScopedInstances();
    expect(app(Entitlements::class)->for($this->orgId)->has(Package::MemberArea))->toBeFalse()
        ->and(app(PortalSync::class)->refreshLines($this->orgId))->toBeFalse();
    $this->artisan('saas:portal:refresh-lines')->assertSuccessful();
});

it('rifiuta righe non valide e un abbonamento senza la riga del piano, senza applicare nulla', function (): void {
    ($this->putV3)(v3Claims($this->orgId, 1, [v3Line('l2', 'addon', 'member_area')]))->assertStatus(422);
    ($this->putV3)(v3Claims($this->orgId, 1, [v3Line('l1', 'plan', 'gestionale', ['period' => 'week'])]))->assertStatus(422);
    ($this->putV3)(v3Claims($this->orgId, 1, [v3Line('l1', 'plan', 'gestionale'), v3Line('r1', 'recharge', 'x_recharge', ['for' => 'pizza'])]))->assertStatus(422);
    ($this->putV3)(v3Claims($this->orgId, 1, [v3Line('l1', 'plan', 'non_esiste')]))->assertStatus(409)->assertExactJson(['error' => 'unknown_plan']);
    expect(DB::table('core.org_entitlements')->where('org_id', $this->orgId)->exists())->toBeFalse();
});

it('tiene un nome libero per l\'ordine, lo nega agli altri e lo lascia all\'associazione creata con quell\'ordine', function (): void {
    $check = fn (string $name, string $order) => $this->postJson('/api/portale/v3/names/check', ['token' => portalToken($this->portal, 'name_check',
        ['name' => $name, 'purpose' => 'org', 'order' => $order])]);

    $check('circolo-beta', 'ord_1')->assertOk()->assertJson(['free' => true]);
    $check('circolo-beta', 'ord_2')->assertOk()->assertExactJson(['free' => false, 'reason' => 'taken']);
    $check('circolo-beta', 'ord_1')->assertOk()->assertJson(['free' => true]);
    $check('portale', 'ord_3')->assertOk()->assertExactJson(['free' => false, 'reason' => 'reserved']);
    $check('polisportiva-alfa', 'ord_3')->assertOk()->assertExactJson(['free' => false, 'reason' => 'taken']);
    $check('X!', 'ord_3')->assertOk()->assertExactJson(['free' => false, 'reason' => 'invalid']);

    // Senza l'ordine giusto il provisioning trova il nome preso; con l'ordine giusto lo prende.
    $provision = fn (array $extra) => $this->postJson('/api/portale/v1/orgs', ['token' => portalToken($this->portal, 'provision', $extra + [
        'ref' => 'sub_beta', 'org' => ['name' => 'Circolo Beta', 'slug' => 'circolo-beta'], 'owner' => ['email' => 'beta@example.com', 'name' => 'Bruno Verdi'],
    ])]);
    $provision([])->assertStatus(409)->assertExactJson(['error' => 'slug_taken']);
    $provision(['order' => 'ord_1'])->assertSuccessful();
    expect(DB::table('core.name_holds')->where('name', 'circolo-beta')->exists())->toBeFalse();

    // Le riserve scadute non contano.
    $check('circolo-gamma', 'ord_4')->assertOk()->assertJson(['free' => true]);
    $this->travel(31)->minutes();
    $check('circolo-gamma', 'ord_5')->assertOk()->assertJson(['free' => true]);
});
