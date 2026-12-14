<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Consent\ConsentBundle;
use App\Modules\Sito\Consent\Responsibility;
use App\Modules\Sito\Contracts\SiteModeration;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\PublishService;
use App\Modules\Sito\Services\ReservedPaths;
use App\Modules\Sito\Services\SiteEditor;
use App\Modules\Sito\Services\SiteModules;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Services\SiteServices;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Il sito pubblicato sul sottodominio: servizio, sospensione, rotte esistenti intatte.
beforeEach(function (): void {
    config(['saas.site.enabled' => true, 'saas.members_domain' => 'associazionesemplice.it']);
    Cache::flush();
    $this->alfa = $this->createOrg('Circolo Alfa');
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 3]], null, null, 'media');
        }
    });
    $this->orgContext()->enter($this->alfa->id);
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-pubblico');
    $this->host = 'http://alfa-pubblico.associazionesemplice.it';
});

it('non serve nulla finché il sito non è pubblicato', function (): void {
    $this->get($this->host.'/')->assertNotFound();
});

it('serve home, pagine e stili del sito pubblicato; il resto è 404', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');

    $home = $this->get($this->host.'/')->assertOk();
    expect($home->headers->get('Content-Type'))->toContain('text/html')
        ->and($home->headers->get('Set-Cookie'))->toBeNull()
        ->and($home->getContent())->toContain('Circolo Alfa');
    $this->get($this->host.'/assets/theme.css')->assertOk()->assertHeader('Content-Type', 'text/css; charset=UTF-8');
    $this->get($this->host.'/non-esiste')->assertNotFound();
    $this->get($this->host.'/assets/../../.env')->assertNotFound();
    $this->get('http://altro-nome.associazionesemplice.it/')->assertNotFound();
});

it('la modifica della bozza non si vede finché non si pubblica di nuovo', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');
    app(SiteEditor::class)->setText($this->site, 'Circolo Alfa', 'home', 'chi-siamo', 'title', 'Titolo segreto in bozza');

    expect($this->get($this->host.'/')->getContent())->not->toContain('Titolo segreto in bozza');
    $this->orgContext()->enter($this->alfa->id);

    app(PublishService::class)->publish(Site::query()->findOrFail($this->site->id), 'Circolo Alfa');
    expect($this->get($this->host.'/')->getContent())->toContain('Titolo segreto in bozza');
});

it('ritirato o sospeso non si vede più; la sospensione si toglie e torna', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');
    $mod = app(SiteModeration::class);

    $mod->suspend($this->alfa->id, $this->site->id, 'Contenuto non conforme');
    $this->get($this->host.'/')->assertStatus(503);
    $this->orgContext()->enter($this->alfa->id);
    $mod->resume($this->alfa->id, $this->site->id);
    $this->get($this->host.'/')->assertOk();
    $this->orgContext()->enter($this->alfa->id);

    app(PublishService::class)->unpublish(Site::query()->findOrFail($this->site->id));
    $this->get($this->host.'/')->assertNotFound();
});

it('senza il pacchetto del sito non risponde', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');
    // Nel test i servizi «per richiesta» restano risolti: senza questo il cambio di piano non si vedrebbe.
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null, null, 'media');
        }
    });

    $this->get($this->host.'/')->assertNotFound();
});

// Guasto del 9/12: l'ente di prova con il Sito «acceso anche fuori piano» (senza pacchetto) non serviva il sito pubblicato.
it('un ente con il Sito acceso fuori piano serve il sito anche senza il pacchetto', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null, null, 'media');
        }
    });
    app(Features::class)->set($this->alfa->id, Feature::Site, FeatureSetting::OnAnyPlan, null);

    $this->get($this->host.'/')->assertOk();
});

it('le rotte esistenti sullo stesso sottodominio non sono catturate dal sito', function (): void {
    $routes = Route::getRoutes();
    foreach ([['GET', '/area'], ['GET', '/area/accesso'], ['POST', '/area/webhook/stripe'], ['GET', '/dona/qualcosa'], ['POST', '/dona/qualcosa']] as [$method, $uri]) {
        $route = $routes->match(Request::create('http://alfa-pubblico.associazionesemplice.it'.$uri, $method));
        expect($route->getName())->not->toBe('site.public', "$method $uri");
    }
    expect($routes->match(Request::create('http://alfa-pubblico.associazionesemplice.it/chi-siamo', 'GET'))->getName())->toBe('site.public');
});

it('serve privacy e sitemap con l\'indirizzo del sito', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');

    $this->get($this->host.'/privacy/')->assertOk();
    $this->get($this->host.'/privacy')->assertOk();
    $map = $this->get($this->host.'/sitemap.xml')->assertOk();
    expect($map->headers->get('Content-Type'))->toContain('application/xml')->and($map->getContent())->toContain('https://alfa-pubblico.associazionesemplice.it/privacy');
});

it('le risposte del sito portano le intestazioni di sicurezza strette, anche dopo il middleware di Core', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');

    foreach (['/', '/assets/site.css', '/privacy/'] as $path) {
        $r = $this->get($this->host.$path)->assertOk();
        expect($r->headers->get('Content-Security-Policy'))->toContain("script-src 'none'")->toContain("frame-ancestors 'none'")->toContain("form-action 'none'")->toContain("base-uri 'none'")
            ->and($r->headers->get('X-Frame-Options'))->toBe('DENY')
            ->and($r->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
            ->and($r->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    }
    app(SiteModeration::class)->suspend($this->alfa->id, $this->site->id, 'Prova');
    $r = $this->get($this->host.'/')->assertStatus(503);
    expect($r->headers->get('X-Content-Type-Options'))->toBe('nosniff')->and($r->headers->get('Content-Security-Policy'))->toContain("script-src 'none'");
});

it('con l\'interruttore del sito spento anche un sito già pubblicato risponde 404', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');
    config(['saas.site.enabled' => false]);

    $this->get($this->host.'/')->assertNotFound();
});

// Guasto del 9/12: l'host dell'applicazione (app.<dominio>) veniva preso come il sito «app» e /associazioni dava 404.
it('l\'host dell\'applicazione e del portale non è mai di un sito: la scelta dell\'associazione resta del gestionale', function (): void {
    config(['app.url' => 'https://app.associazionesemplice.it', 'saas.public_url' => 'https://portale.associazionesemplice.it']);
    $user = $this->createUser('commercialista@example.com', twoFactor: true);
    $beta = $this->createOrg('Circolo Beta');
    $this->addOperator($this->alfa, $user, OrgRole::Accountant);
    $this->addOperator($beta, $user, OrgRole::Accountant);

    $this->actingAs($user)->get('https://app.associazionesemplice.it/associazioni')
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Orgs/Choose')->has('orgs', 2));
    // La radice dell'applicazione resta del gestionale (non diventa il sito «app»), e i nomi veri passano il vincolo.
    $this->get('https://app.associazionesemplice.it/')->assertRedirect('/gestionale');
    expect(preg_match('/^'.ReservedPaths::sitePattern().'$/', 'app'))->toBe(0)
        ->and(preg_match('/^'.ReservedPaths::sitePattern().'$/', 'app-sport'))->toBe(1)
        ->and(preg_match('/^'.ReservedPaths::sitePattern().'$/', 'prova-pilota'))->toBe(1);
    expect(ReservedPaths::isReservedLabel('app'))->toBeTrue()->and(ReservedPaths::isReservedLabel('portale'))->toBeTrue()
        ->and(ReservedPaths::isReservedLabel('alfa-pubblico'))->toBeFalse()
        ->and(ReservedPaths::isReserved('associazioni'))->toBeTrue();
});

it('con un servizio collegato la pagina pubblica apre solo il nostro script e i suoi host, e serve consenso.js', function (): void {
    app(SiteServices::class)->enable($this->site, 'ga4', ['id' => 'G-ABC123XYZ9'], Responsibility::VERSION, (string) Str::uuid7());
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');

    $home = $this->get($this->host.'/')->assertOk();
    expect($home->headers->get('Content-Security-Policy'))->toContain("script-src 'self' https://www.googletagmanager.com")
        ->and($home->getContent())->toContain('assets/consenso.js')->not->toContain('googletagmanager');
    $this->get($this->host.'/assets/consenso.js')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8')->assertSee('G-ABC123XYZ9', false);
    $this->get($this->host.'/cookie')->assertOk()->assertSee('Google Analytics 4');
});

it('se l\'ente chiede il consenso per le statistiche, conta solo chi le ha accettate', function (): void {
    $this->site->stats_enabled = true;
    $this->site->stats_consent = true;
    $this->site->save();
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');
    $bundle = new ConsentBundle([], true);
    $visits = fn (): int => $this->orgContext()->run($this->alfa->id, fn (): int => (int) DB::table('sites.site_visits')->sum('hits'));

    $this->get($this->host.'/', ['User-Agent' => 'Mozilla/5.0'])->assertOk();
    expect($visits())->toBe(0);

    $cookie = (string) json_encode(['v' => $bundle->version(), 'c' => ['statistics']]);
    $this->withUnencryptedCookie('consenso_sito', $cookie)->get($this->host.'/', ['User-Agent' => 'Mozilla/5.0'])->assertOk();
    expect($visits())->toBe(1);
});

it('va sul sito solo il modulo script approvato e acceso', function (): void {
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');
    $modules = app(SiteModules::class);
    $user = (string) Str::uuid7();
    $id = $modules->submit($this->alfa->id, $this->site->id, 'Chat', 'marketing', 'window.chat = 1;', [], ['api.example.org'], Responsibility::VERSION, $user);
    $file = '/assets/moduli/'.substr($modules->pending()[0]['hash'], 0, 16).'.js';

    $this->get($this->host.$file)->assertNotFound();
    expect((string) $this->get($this->host.'/')->headers->get('Content-Security-Policy'))->toContain("script-src 'none'");

    $modules->approve($id, (string) Str::uuid7());
    $page = $this->get($this->host.'/')->assertOk();
    expect((string) $page->headers->get('Content-Security-Policy'))->toContain("script-src 'self' https://api.example.org");
    $this->get($this->host.$file)->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8')->assertSee('window.chat = 1;', false);

    $modules->setActive($this->alfa->id, $id, false, $user);
    $this->get($this->host.$file)->assertNotFound();
});
