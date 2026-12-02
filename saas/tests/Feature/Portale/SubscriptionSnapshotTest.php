<?php

declare(strict_types=1);

use App\Modules\Piattaforma\Catalogo\CatalogPublisher;
use App\Modules\Piattaforma\Catalogo\CatalogValidator;
use App\Modules\Piattaforma\Catalogo\DbCatalog;
use App\Modules\Piattaforma\Contracts\Catalog;
use App\Modules\Portale\Contracts\Entitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/PortalHelpers.php';
require_once dirname(__DIR__).'/Piattaforma/StaffHelpers.php';

/*
 * Foto di ciò che il cliente ha comprato (piano add-on del 2/12/2026): gli addon hanno una versione come i piani; chi ha
 * comprato una versione la tiene ai rinnovi anche se il catalogo cambia; ogni abbonamento ricevuto lascia una riga in
 * core.org_subscriptions. Dati inventati.
 */

beforeEach(function (): void {
    Notification::fake();
    // Come dopo un rilascio: il catalogo iniziale è già una revisione (serve per ritrovare le versioni vecchie).
    app(DbCatalog::class)->align();
    $this->portal = fakePortal();
    $this->orgId = (string) $this->postJson('/api/portale/v1/orgs', ['token' => portalToken($this->portal, 'provision', [
        'ref' => 'sub_123',
        'org' => ['name' => 'Polisportiva Alfa', 'slug' => 'polisportiva-alfa'],
        'owner' => ['email' => 'titolare@example.com', 'name' => 'Anna Rossi'],
    ])])->json('org_id');
});

/** Pubblica una revisione nuova in cui l'addon $code dà $operators operatori, con la versione indicata. */
function publishOperatorsAddon(string $code, int $operators, int $version): void
{
    $document = app(Catalog::class)->published()->document;
    $rev = (int) DB::table('core.catalog_revisions')->max('rev') + 1;
    $document['rev'] = $rev;
    foreach ($document['addons'] as $i => $addon) {
        if ($addon['code'] === $code) {
            $document['addons'][$i]['addon_version'] = $version;
            $document['addons'][$i]['grants'] = ['operators' => $operators];
        }
    }
    DB::table('core.catalog_revisions')->insert(['rev' => $rev, 'document' => json_encode($document, JSON_THROW_ON_ERROR), 'note' => 'Prova', 'published_at' => now()]);
    app(DbCatalog::class)->refresh();
    app()->forgetScopedInstances();
}

it('un rinnovo resta sulla versione dell\'addon comprata, un cliente nuovo prende quella in vendita', function (): void {
    putSubscription($this->portal, subscriptionClaims($this->orgId, 1), $this->orgId)->assertOk();
    expect(app(Entitlements::class)->for($this->orgId)->operators)->toBe(3); // 1 del piano + 2 × 1

    // Il catalogo cambia: «una persona in più» diventa versione 2 e dà due operatori.
    publishOperatorsAddon('operators_extra', 2, 2);

    // Rinnovo con gli stessi addon: resta la versione 1.
    putSubscription($this->portal, subscriptionClaims($this->orgId, 2), $this->orgId)->assertOk();
    app()->forgetScopedInstances();
    expect(app(Entitlements::class)->for($this->orgId)->operators)->toBe(3);
    $stored = json_decode((string) DB::table('core.org_entitlements')->where('org_id', $this->orgId)->value('claims'), true);
    expect(collect($stored['subscription']['addons'])->firstWhere('code', 'operators_extra')['version'])->toBe(1);

    // Il portale chiede esplicitamente la versione 2 (cliente passato al listino nuovo): vale quella.
    $claims = subscriptionClaims($this->orgId, 3);
    $claims['addons'][0] = ['code' => 'operators_extra', 'qty' => 2, 'version' => 2];
    putSubscription($this->portal, $claims, $this->orgId)->assertOk();
    app()->forgetScopedInstances();
    expect(app(Entitlements::class)->for($this->orgId)->operators)->toBe(5); // 1 + 2 × 2
});

it('ogni abbonamento ricevuto lascia una foto con versioni, soci, prezzo e limiti', function (): void {
    putSubscription($this->portal, subscriptionClaims($this->orgId, 1), $this->orgId)->assertOk();
    putSubscription($this->portal, subscriptionClaims($this->orgId, 2, ['status' => 'past_due']), $this->orgId)->assertOk();

    $rows = DB::table('core.org_subscriptions')->where('org_id', $this->orgId)->orderBy('rev')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[1]->status)->toBe('past_due');
    $snapshot = json_decode((string) $rows[0]->snapshot, true);
    expect($snapshot['plan'])->toBe('gestionale')
        ->and($snapshot['plan_version'])->toBe(1)
        ->and($snapshot['members'])->toBe(150)
        ->and($snapshot['price_cents'])->toBe(29000)
        // jsonb non conserva l'ordine delle chiavi: si confronta il contenuto.
        ->and($snapshot['addons'])->toEqual([
            ['code' => 'operators_extra', 'qty' => 2, 'version' => 1],
            ['code' => 'member_area', 'qty' => 1, 'version' => 1],
            ['code' => 'resources_hourly_web', 'qty' => 1, 'version' => 1],
        ])
        ->and($snapshot['limits']['operators'])->toBe(3)
        ->and(array_keys($snapshot['limits']['packages']))->toContain('member_area');
});

it('una versione di addon già pubblicata non si modifica: si pubblica la successiva', function (): void {
    $document = app(Catalog::class)->published()->document;
    foreach ($document['addons'] as $i => $addon) {
        if ($addon['code'] === 'operators_extra') {
            $document['addons'][$i]['prices'][0]['amount_cents'] = 999;
        }
    }
    $draft = CatalogValidator::input($document);
    $staff = makeStaff();
    $publisher = app(CatalogPublisher::class);

    $publisher->saveDraft($draft, $staff->id);
    expect(fn () => $publisher->publish($staff->id, 'Prova'))->toThrow(InvalidArgumentException::class);

    // Con la versione successiva si pubblica, e la versione 1 resta nell'archivio.
    foreach ($draft['addons'] as $i => $addon) {
        if ($addon['code'] === 'operators_extra') {
            $draft['addons'][$i]['addon_version'] = 2;
        }
    }
    $publisher->saveDraft($draft, $staff->id);
    $publisher->publish($staff->id, 'Prova');
    expect(app(Catalog::class)->addon('operators_extra', 2))->not->toBeNull()
        ->and(app(Catalog::class)->addon('operators_extra', 1))->not->toBeNull();
});

it('un addon che ne richiede un altro non si vende da solo', function (): void {
    $document = app(Catalog::class)->published()->document;
    $rev = (int) DB::table('core.catalog_revisions')->max('rev') + 1;
    $document['rev'] = $rev;
    foreach ($document['addons'] as $i => $addon) {
        if ($addon['code'] === 'resources_hourly_web') {
            $document['addons'][$i]['requires'] = ['member_area'];
        }
    }
    CatalogValidator::validate(CatalogValidator::input($document));
    DB::table('core.catalog_revisions')->insert(['rev' => $rev, 'document' => json_encode($document, JSON_THROW_ON_ERROR), 'note' => 'Prova', 'published_at' => now()]);
    app(DbCatalog::class)->refresh();
    app()->forgetScopedInstances();

    $claims = subscriptionClaims($this->orgId, 1, ['addons' => [['code' => 'resources_hourly_web', 'qty' => 1]]]);
    putSubscription($this->portal, $claims, $this->orgId)->assertStatus(409)->assertExactJson(['error' => 'addon_not_allowed']);
    putSubscription($this->portal, subscriptionClaims($this->orgId, 1), $this->orgId)->assertOk();

    // Un pacchetto richiesto che non esiste nel catalogo: il catalogo non si valida.
    $document['addons'][0]['requires'] = ['non_esiste'];
    expect(fn () => CatalogValidator::validate(CatalogValidator::input($document)))->toThrow(InvalidArgumentException::class);
});
