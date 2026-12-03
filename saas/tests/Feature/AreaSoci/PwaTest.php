<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Inertia\Testing\AssertableInertia as Assert;

// App installabile dell'area soci: spenta di default, manifest e service worker solo sotto /area/. Nomi inventati.

beforeEach(function (): void {
    config(['saas.member_app.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'member_app' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Epsilon');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $this->anna = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']));
});

function pwaMemberCookie(object $test): string
{
    $link = (string) $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$test->anna->id}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));

    return (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
}

function pwaTurnOn(object $test, array $extra = []): void
{
    $test->actingAs($test->owner)->put('/gestionale/area-soci/app', ['enabled' => true] + $extra)->assertSessionHas('status');
}

it('è spenta di default: niente manifest né pagina offline, il service worker si toglie da solo, nessun invito nelle pagine', function (): void {
    $this->get($this->host.'/area/app.webmanifest')->assertNotFound();
    $this->get($this->host.'/area/offline')->assertNotFound();
    $worker = $this->get($this->host.'/area/sw.js')->assertOk()->assertHeader('Service-Worker-Allowed', '/area/');
    expect($worker->getContent())->toContain('unregister')->not->toContain('caches.add');
    $cookie = pwaMemberCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $page) => $page->where('member.pwa', null));
});

it('accesa dal gestionale: manifest nel perimetro dell\'area, nomi scelti e icone', function (): void {
    pwaTurnOn($this, ['name' => 'Epsilon Soci', 'short_name' => 'Epsilon']);

    $manifest = $this->get($this->host.'/area/app.webmanifest')->assertOk()->json();
    expect($manifest['name'])->toBe('Epsilon Soci')->and($manifest['short_name'])->toBe('Epsilon')->and($manifest['scope'])->toBe('/area/')
        ->and($manifest['start_url'])->toStartWith('/area/')->and($manifest['display'])->toBe('standalone')
        ->and(array_column($manifest['icons'], 'sizes'))->toBe(['192x192', '512x512']);
    $this->get($this->host.'/area/app.webmanifest')->assertHeader('Content-Type', 'application/manifest+json; charset=utf-8');

    $cookie = pwaMemberCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $page) => $page->where('member.pwa.short', 'Epsilon'));
    // Senza nomi scelti vale il nome dell'associazione, il nome corto è al massimo di 12 caratteri.
    $this->actingAs($this->owner)->put('/gestionale/area-soci/app', ['enabled' => true, 'name' => '', 'short_name' => ''])->assertSessionHas('status');
    $manifest = $this->get($this->host.'/area/app.webmanifest')->json();
    expect($manifest['name'])->toBe('Circolo Epsilon')->and(mb_strlen($manifest['short_name']))->toBeLessThanOrEqual(12);
});

it('il service worker non salva le pagine con i dati personali: solo la tessera offline e i file di interfaccia', function (): void {
    pwaTurnOn($this);

    $worker = $this->get($this->host.'/area/sw.js')->assertOk()->assertHeader('Service-Worker-Allowed', '/area/');
    $js = $worker->getContent();
    expect($js)->toContain("const OFFLINE = '/area/offline';")->and($js)->toContain("const AREA_PATHS = ['/area', '/area/'];")
        ->and($js)->toContain("if (req.method !== 'GET') { return; }")->and($js)->toContain('/build/assets/')
        ->and($js)->not->toContain('/gestionale')->and($js)->not->toContain('/area/quote')->and($js)->not->toContain('/area/profilo');

    $page = $this->get($this->host.'/area/offline')->assertOk();
    expect($page->getContent())->toContain('Sei offline')->toContain('Circolo Epsilon');

    // I file si ricontrollano con l'ETag: invariati rispondono 304.
    $etag = (string) $this->get($this->host.'/area/app.webmanifest')->headers->get('ETag');
    expect($etag)->not->toBe('');
    $this->withHeaders(['If-None-Match' => $etag])->get($this->host.'/area/app.webmanifest')->assertStatus(304);
});

it('solo chi può cambiare le impostazioni accende l\'app', function (): void {
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $this->actingAs($op)->put('/gestionale/area-soci/app', ['enabled' => true])->assertForbidden();
    $this->get($this->host.'/area/app.webmanifest')->assertNotFound();
});
