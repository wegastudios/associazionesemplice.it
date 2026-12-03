<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\PublishService;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Il sito sull'indirizzo proprio dell'associazione: solo se verificato (stato «active») e assegnato a quel sito.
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
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-dominio');
    $this->state = function (string $state): void {
        DB::connection('pgsql')->table('core.org_domains')->updateOrInsert(['org_id' => $this->alfa->id], ['domain' => 'circoloalfa.it', 'state' => $state, 'requested_at' => now()]);
        Cache::flush();
    };
});

it('senza indirizzo verificato non si può usare', function (): void {
    expect(fn () => app(SiteService::class)->useOwnDomain($this->site, true))->toThrow(SiteError::class, 'verificato');
    ($this->state)('pending');
    expect(fn () => app(SiteService::class)->useOwnDomain($this->site, true))->toThrow(SiteError::class, 'verificato');
});

it('con l\'indirizzo verificato il sito pubblicato risponde anche lì, con indirizzi suoi', function (): void {
    ($this->state)('active');
    $site = app(SiteService::class)->useOwnDomain($this->site, true);
    app(PublishService::class)->publish($site, 'Circolo Alfa');
    $this->orgContext()->enter($this->alfa->id);

    $r = $this->get('http://circoloalfa.it/')->assertOk();
    expect($r->headers->get('Content-Security-Policy'))->toContain("script-src 'none'")->and($r->getContent())->toContain('Circolo Alfa');
    $this->get('http://circoloalfa.it/privacy/')->assertOk();
    $this->get('http://altro-dominio.it/')->assertNotFound();
    $this->get('http://alfa-dominio.associazionesemplice.it/')->assertOk();
});

it('se l\'indirizzo non è più verificato o il sito è ritirato, non risponde', function (): void {
    ($this->state)('active');
    $site = app(SiteService::class)->useOwnDomain($this->site, true);
    app(PublishService::class)->publish($site, 'Circolo Alfa');
    $this->orgContext()->enter($this->alfa->id);
    $this->get('http://circoloalfa.it/')->assertOk();

    ($this->state)('pending');
    $this->get('http://circoloalfa.it/')->assertNotFound();

    ($this->state)('active');
    app(PublishService::class)->unpublish(Site::query()->findOrFail($this->site->id));
    $this->get('http://circoloalfa.it/')->assertNotFound();
});

it('l\'indirizzo va a un sito solo; si può togliere', function (): void {
    ($this->state)('active');
    $other = app(SiteService::class)->create('Secondo', Profile::Asd, 'alfa-secondo');
    app(SiteService::class)->useOwnDomain($this->site, true);

    expect(fn () => app(SiteService::class)->useOwnDomain($other, true))->toThrow(SiteError::class, 'già usato');
    app(SiteService::class)->useOwnDomain(Site::query()->findOrFail($this->site->id), false);
    expect(app(SiteService::class)->useOwnDomain($other, true)->custom_domain)->toBe('circoloalfa.it');
});

it('i nostri indirizzi non finiscono mai nella rotta dei domini propri', function (): void {
    $this->get('http://app.associazionesemplice.it/')->assertStatus(302);
});
