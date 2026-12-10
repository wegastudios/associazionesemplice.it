<?php

declare(strict_types=1);

use App\Modules\Piattaforma\Catalogo\CatalogPublisher;
use App\Modules\Piattaforma\Catalogo\DbCatalog;
use App\Modules\Piattaforma\Contracts\PlanLimits;
use App\Modules\Piattaforma\Contracts\UnknownPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/StaffHelpers.php';
require_once dirname(__DIR__).'/Portale/PortalHelpers.php';

/** La bozza di partenza: il catalogo iniziale con, a scelta, una versione 2 del piano. */
function draftWithNewVersion(string $name = 'Gestionale 2'): array
{
    /** @var array<string, mixed> $catalog */
    $catalog = config('catalogo');
    $plan = $catalog['plans'][0];
    $plan['plan_version'] = 2;
    $plan['name'] = $name;
    $plan['visible'] = true;
    $catalog['plans'] = [$plan];
    // Con un solo piano, i pacchetti non possono più indicare gli altri.
    foreach ($catalog['addons'] as $i => $addon) {
        // Cambiare dove si vende cambia l'addon: è la sua versione successiva (quella pubblicata non si modifica).
        if (array_key_exists('plans', $addon)) {
            $catalog['addons'][$i]['addon_version'] = 2;
        }
        unset($catalog['addons'][$i]['plans']);
    }

    return $catalog;
}

beforeEach(function (): void {
    fakePortal();
    Http::fake(['*' => Http::response([], 200)]);
    // Come dopo un rilascio: il catalogo è già allineato alla configurazione (la lettura non scrive).
    app(DbCatalog::class)->align();
    $this->staff = makeStaff();
    loginStaff($this, $this->staff);
});

it('salva la bozza, la pubblica come revisione successiva e avvisa il portale', function (): void {
    $this->get('/saas/admin/catalogo')->assertOk()->assertSee('revisione 3');
    $this->get('/saas/admin/catalogo/bozza')->assertOk();

    $this->post('/saas/admin/catalogo/bozza', ['document' => json_encode(draftWithNewVersion())])->assertRedirect('/saas/admin/catalogo');
    // La bozza non è visibile al portale finché non si pubblica.
    expect(json_decode((string) $this->get('/api/catalogo/v1')->getContent(), true)['rev'])->toBe(3);

    $this->post('/saas/admin/catalogo/pubblica', ['note' => 'Nuova versione'])->assertRedirect('/saas/admin/catalogo');

    $doc = json_decode((string) $this->get('/api/catalogo/v1')->getContent(), true);
    expect($doc['rev'])->toBe(4)->and($doc['plans'][0]['plan_version'])->toBe(2)
        ->and(DB::table('core.catalog_revisions')->where('rev', 2)->exists())->toBeTrue()
        ->and(DB::table('core.catalog_draft')->exists())->toBeFalse()
        ->and(DB::table('core.platform_audit')->where('action', 'catalog.published')->exists())->toBeTrue();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/saas/v1/catalog-changed') && is_string($request['token'] ?? null));
});

it('non salva una bozza non valida', function (): void {
    $bad = draftWithNewVersion();
    $bad['plans'][0]['prices'][0]['base_cents'] = 15.5;

    $this->post('/saas/admin/catalogo/bozza', ['document' => json_encode($bad)])->assertOk()->assertSee('base_cents');
    $this->post('/saas/admin/catalogo/bozza', ['document' => '{non json'])->assertOk()->assertSee('JSON non valido');

    expect(DB::table('core.catalog_draft')->exists())->toBeFalse();
});

it('non permette di cambiare una versione già pubblicata', function (): void {
    $changed = draftWithNewVersion('Gestionale ritoccato');
    $changed['plans'][0]['plan_version'] = 1; // stessa versione del catalogo in vigore, ma con altri contenuti
    $this->post('/saas/admin/catalogo/bozza', ['document' => json_encode($changed)])->assertRedirect('/saas/admin/catalogo');

    $this->post('/saas/admin/catalogo/pubblica')->assertRedirect('/saas/admin/catalogo')->assertSessionHasErrors('publish');

    expect(DB::table('core.catalog_revisions')->count())->toBeLessThanOrEqual(2);
});

it('non pubblica senza bozza', function (): void {
    $this->post('/saas/admin/catalogo/pubblica')->assertSessionHasErrors('publish');
});

it('conosce ancora le versioni dei piani che non sono più in vendita', function (): void {
    $this->post('/saas/admin/catalogo/bozza', ['document' => json_encode(draftWithNewVersion())]);
    $this->post('/saas/admin/catalogo/pubblica')->assertRedirect();

    $limits = app(PlanLimits::class);
    expect($limits->resolve('gestionale', 2, [], 10)['operators'])->toBe(1)
        // La versione 1 non è più nel catalogo servito, ma chi l'ha comprata resta sulla sua versione.
        ->and($limits->resolve('gestionale', 1, [], 10)['operators'])->toBe(1)
        ->and(fn () => $limits->resolve('gestionale', 9, [], 10))->toThrow(UnknownPlan::class);
});

it('al solo lettura mostra il catalogo ma non lo fa modificare', function (): void {
    $this->post('/saas/admin/esci');
    $readonly = makeStaff('lettura@example.test', 'readonly');
    loginStaff($this, $readonly);

    $this->get('/saas/admin/catalogo')->assertOk();
    $this->get('/saas/admin/catalogo/bozza')->assertOk()->assertSee('sola lettura');
    $this->post('/saas/admin/catalogo/bozza', ['document' => json_encode(draftWithNewVersion())])->assertForbidden();
    $this->post('/saas/admin/catalogo/pubblica')->assertForbidden();
});

it('prepara in bozza il listino a tre piani dal catalogo in vigore, senza pubblicare', function (): void {
    // Il catalogo in vigore è quello già venduto: piano a scaglioni visibile, versione 1.
    $current = config('catalogo');
    $current['plans'] = [array_replace($current['plans'][0], ['visible' => true])];
    // Il catalogo già venduto non conosce i tre piani: i suoi pacchetti non li nominano.
    $current['addons'] = array_map(function (array $a): array {
        unset($a['plans']);

        return array_replace($a, ['visible' => true]);
    }, $current['addons']);
    $this->post('/saas/admin/catalogo/bozza', ['document' => json_encode($current)])->assertRedirect();
    $this->post('/saas/admin/catalogo/pubblica')->assertRedirect();

    $this->artisan('saas:catalog:prepare-tiers', ['email' => $this->staff->email])->assertSuccessful();

    $draft = json_decode((string) DB::table('core.catalog_draft')->value('document'), true);
    $versions = array_map(fn (array $p): string => $p['code'].'@'.$p['plan_version'].($p['visible'] ? '+' : '-'), $draft['plans']);
    expect($versions)->toBe(['gestionale@1+', 'gestionale@2-', 'piccola@1+', 'media@1+', 'grande@1+']);
    $addons = array_column($draft['addons'], 'visible', 'code');
    expect($addons['member_area'])->toBeFalse()->and($addons['site'])->toBeFalse();
    expect(app(CatalogPublisher::class)->hasDraft())->toBeTrue();

    $this->post('/saas/admin/catalogo/pubblica')->assertRedirect();
    $this->artisan('saas:catalog:prepare-tiers', ['email' => 'nessuno@example.test'])->assertFailed();
});

it('nasconde il Sito e lo include nella Grande: prima solo le differenze, poi una revisione, e nient\'altro cambia', function (): void {
    // Il catalogo già pubblicato: Sito visibile a 19 €, non incluso nella Grande.
    $current = config('catalogo');
    foreach ($current['plans'] as $i => $plan) {
        $current['plans'][$i]['plan_version'] = 2;
        if ($plan['code'] === 'grande') {
            unset($current['plans'][$i]['limits']['packages']['site']);
            $current['plans'][$i]['features']['site'] = ['state' => 'excluded'];
        }
    }
    foreach ($current['addons'] as $i => $addon) {
        if ($addon['code'] === 'site') {
            $prices = array_map(fn (array $p): array => array_replace($p, ['amount_cents' => 1900]), $addon['prices']);
            $current['addons'][$i] = array_replace($addon, ['addon_version' => 2, 'visible' => true, 'prices' => $prices]);
        }
    }
    app(CatalogPublisher::class)->saveDraft($current, $this->staff->id);
    $rev = app(CatalogPublisher::class)->publish($this->staff->id);
    $before = app(DbCatalog::class)->published()->document;

    $this->artisan('saas:catalog:hide-site')->expectsOutputToContain('niente salvato')->assertSuccessful();
    expect(app(CatalogPublisher::class)->hasDraft())->toBeFalse()
        ->and((int) DB::table('core.catalog_revisions')->max('rev'))->toBe($rev);

    $this->artisan('saas:catalog:hide-site', ['--publish' => true])->assertSuccessful();
    $after = app(DbCatalog::class)->published()->document;
    expect($after['rev'])->toBe($rev + 1)->and(array_column($after['plans'], 'code'))->toBe(array_column($before['plans'], 'code'));
    $old = array_column($before['plans'], null, 'code');
    $new = array_column($after['plans'], null, 'code');
    expect($new['grande']['plan_version'])->toBe(3)
        ->and($new['grande']['limits']['packages']['site'])->toBe(['sites' => 1])
        ->and($new['grande']['prices'])->toEqual($old['grande']['prices']);
    $oldAddons = array_column($before['addons'], null, 'code');
    $newAddons = array_column($after['addons'], null, 'code');
    expect($newAddons['site']['visible'])->toBeFalse()->and($newAddons['site']['addon_version'])->toBe(3)
        ->and(array_unique(array_column($newAddons['site']['prices'], 'amount_cents')))->toBe([0]);
    unset($old['grande'], $new['grande'], $oldAddons['site'], $newAddons['site']);
    expect($new)->toEqual($old)->and($newAddons)->toEqual($oldAddons)->and($after['terms'])->toEqual($before['terms']);
    // La versione di prima resta leggibile per chi l'avesse comprata.
    expect(app(DbCatalog::class)->plan('grande', 2))->not->toBeNull();

    $this->artisan('saas:catalog:hide-site', ['--publish' => true])->assertFailed();
});

it('non nasconde il Sito se c\'è già una bozza: pubblicherebbe anche le sue modifiche', function (): void {
    app(CatalogPublisher::class)->saveDraft(draftWithNewVersion(), $this->staff->id);

    $this->artisan('saas:catalog:hide-site', ['--publish' => true])->assertFailed();
    expect(app(CatalogPublisher::class)->hasDraft())->toBeTrue();
});
