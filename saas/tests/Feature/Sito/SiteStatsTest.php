<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\PublishService;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Services\SiteStats;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Statistiche senza cookie: solo contatori per giorno e pagina, spente di partenza, niente robot, niente dati personali.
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
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-stat');
    app(PublishService::class)->publish(Site::query()->findOrFail($this->site->id), 'Circolo Alfa');
    $this->host = 'http://alfa-stat.associazionesemplice.it';
    $this->turn = function (bool $on): void {
        $this->orgContext()->enter($this->alfa->id);
        $site = Site::query()->findOrFail($this->site->id);
        $site->stats_enabled = $on;
        $site->save();
    };
});

it('spente di partenza: non conta nulla', function (): void {
    $this->get($this->host.'/')->assertOk();
    $this->orgContext()->enter($this->alfa->id);

    expect(app(SiteStats::class)->summary($this->site->id)['total'])->toBe(0);
});

it('accese: conta le pagine, non i file né i robot, e non mette cookie', function (): void {
    ($this->turn)(true);
    $r = $this->get($this->host.'/')->assertOk();
    $this->get($this->host.'/')->assertOk();
    $this->get($this->host.'/privacy/')->assertOk();
    $this->get($this->host.'/assets/theme.css')->assertOk();
    $this->withHeaders(['User-Agent' => 'Googlebot/2.1'])->get($this->host.'/')->assertOk();
    $this->get($this->host.'/non-esiste')->assertNotFound();
    $this->orgContext()->enter($this->alfa->id);

    $s = app(SiteStats::class)->summary($this->site->id);
    expect($r->headers->get('Set-Cookie'))->toBeNull()->and($s['total'])->toBe(3)->and($s['pages'][0])->toBe(['path' => '/', 'hits' => 2])
        ->and($s['pages'][1])->toBe(['path' => '/privacy/', 'hits' => 1]);
});

it('si accendono e spengono dall\'editor e non salvano nessun dato personale', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    $columns = DB::select("select column_name from information_schema.columns where table_schema = 'sites' and table_name = 'site_visits' order by column_name");

    expect(array_map(static fn ($c): string => $c->column_name, $columns))->toBe(['day', 'hits', 'org_id', 'path', 'site_id']);
});

it('la pagina privacy nomina le statistiche solo quando sono accese', function (): void {
    expect($this->get($this->host.'/privacy/')->assertOk()->getContent())->not->toContain('in forma anonima');

    ($this->turn)(true);
    Cache::flush();

    expect($this->get($this->host.'/privacy/')->assertOk()->getContent())->toContain('in forma anonima')->toContain('senza cookie');
});
