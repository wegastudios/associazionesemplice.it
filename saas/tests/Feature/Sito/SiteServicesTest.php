<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Consent\Responsibility;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteServiceLog;
use App\Modules\Sito\Models\SiteServiceSetting;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Services\SiteServices;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Servizi collegati a un sito: presa visione obbligatoria, valori controllati, registro non modificabile.
beforeEach(function (): void {
    $this->alpha = $this->createOrg('Circolo Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 2]], null);
        }
    });
    $this->orgContext()->enter($this->alpha->id);
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-servizi');
    $this->other = app(SiteService::class)->create('Altro', Profile::Aps, 'alfa-altro');
    $this->user = (string) Str::uuid7();
    $this->services = app(SiteServices::class);
});

it('accende, aggiorna e spegne un servizio con il registro', function (): void {
    $this->services->enable($this->site, 'ga4', ['id' => 'G-ABC123XYZ9'], Responsibility::VERSION, $this->user);
    $this->services->enable($this->site, 'ga4', ['id' => 'G-DEF456XYZ9'], Responsibility::VERSION, $this->user);
    $this->services->enable($this->other, 'ga4', ['id' => 'G-GHI789XYZ9'], Responsibility::VERSION, $this->user);

    expect($this->services->active($this->site))->toBe(['ga4' => ['id' => 'G-DEF456XYZ9']])
        ->and(SiteServiceSetting::query()->count())->toBe(2);

    $this->services->disable($this->site, 'ga4', $this->user);
    $this->services->disable($this->site, 'ga4', $this->user);

    expect($this->services->active($this->site))->toBe([])
        ->and($this->services->active($this->other))->toBe(['ga4' => ['id' => 'G-GHI789XYZ9']])
        ->and(SiteServiceLog::query()->where('site_id', $this->site->id)->pluck('action')->sort()->values()->all())->toBe(['off', 'on', 'on'])
        ->and(SiteServiceLog::query()->where('action', 'on')->value('ack_version'))->toBe(Responsibility::VERSION);
});

it('rifiuta senza presa visione, con valori sbagliati o servizio sconosciuto, senza scrivere nulla', function (): void {
    expect(fn () => $this->services->enable($this->site, 'ga4', ['id' => 'G-ABC123XYZ9'], null, $this->user))->toThrow(SiteError::class, 'accettare')
        ->and(fn () => $this->services->enable($this->site, 'ga4', ['id' => 'x'], Responsibility::VERSION, $this->user))->toThrow(SiteError::class, 'non valido')
        ->and(fn () => $this->services->enable($this->site, 'codice-libero', [], Responsibility::VERSION, $this->user))->toThrow(SiteError::class, 'sconosciuto')
        ->and(SiteServiceSetting::query()->count())->toBe(0)
        ->and(SiteServiceLog::query()->count())->toBe(0);
});

it('il registro non si modifica e un altro ente non vede niente', function (): void {
    $this->services->enable($this->site, 'vimeo', ['video' => '123456789'], Responsibility::VERSION, $this->user);

    expect(fn () => DB::connection($this->site->getConnectionName())->transaction(
        fn () => DB::connection($this->site->getConnectionName())->table('sites.site_service_log')->delete()
    ))->toThrow(QueryException::class);

    $this->orgContext()->enter($this->beta->id);

    expect(SiteServiceSetting::query()->count())->toBe(0)->and(SiteServiceLog::query()->count())->toBe(0);
});
