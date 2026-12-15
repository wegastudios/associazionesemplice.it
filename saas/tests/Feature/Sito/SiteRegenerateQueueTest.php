<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Http\Controllers\SitesController;
use App\Modules\Sito\Jobs\RegenerateSite;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteComposer;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// La riscrittura con l'AI gira in coda: la richiesta risponde subito, lo stato sta sul sito.
beforeEach(function (): void {
    config(['saas.site.enabled' => true, 'saas.site.require_own_key' => false]);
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
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-coda');
});

it('il lavoro riscrive la bozza e rimette il sito a riposo', function (): void {
    $site = Site::query()->findOrFail($this->site->id);
    $site->regen_status = 'running';
    $site->save();

    (new RegenerateSite($this->alfa->id, $site->id, 'Circolo Alfa', null))->handle(app(SiteComposer::class));
    $this->orgContext()->enter($this->alfa->id);

    $after = Site::query()->findOrFail($this->site->id);
    expect($after->regen_status)->toBe('idle')->and($after->regen_message)->toBeNull()->and($after->draft_spec)->not->toBeNull();
});

it('se non si può riscrivere il sito, il lavoro segna l\'errore per il cliente', function (): void {
    $site = Site::query()->findOrFail($this->site->id);
    $site->regen_status = 'running';
    $site->save();

    (new RegenerateSite($this->alfa->id, $site->id, 'Circolo Alfa', str_repeat('a', 1001)))->handle(app(SiteComposer::class));
    $this->orgContext()->enter($this->alfa->id);

    $after = Site::query()->findOrFail($this->site->id);
    expect($after->regen_status)->toBe('failed')->and($after->regen_message)->toContain('troppo lunga');
});

it('una seconda richiesta mentre la prima è in corso non parte', function (): void {
    Queue::fake();
    $site = Site::query()->findOrFail($this->site->id);
    $site->regen_status = 'running';
    $site->regen_started_at = now()->toImmutable();
    $site->save();

    $controller = app(SitesController::class);
    $request = Request::create('/x', 'POST', ['instruction' => 'ciao']);

    expect(fn () => $controller->regenerate($request, $site->id))->toThrow(ValidationException::class);
    Queue::assertNothingPushed();
});

it('«Scrivi il sito» mette in coda il lavoro lungo e segna la riscrittura in corso', function (): void {
    Queue::fake();
    $site = Site::query()->findOrFail($this->site->id);

    app(SitesController::class)->regenerate(Request::create('/x', 'POST', ['instruction' => 'più giovane']), $site->id);

    Queue::assertPushedOn('long', RegenerateSite::class, fn (RegenerateSite $job): bool => $job->instruction === 'più giovane' && $job->siteId === $site->id);
    expect(Site::query()->findOrFail($site->id)->regen_status)->toBe('running');
});
