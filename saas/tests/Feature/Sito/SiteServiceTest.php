<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteAddOnData;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Support\Carbon;

// Siti dell'associazione: quantità comprata, nome unico in tutto il jolly, cambio una volta l'anno, cancellazione.
beforeEach(function (): void {
    $this->alpha = $this->createOrg('Circolo Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    $this->sitesBought = 2;
    app()->instance(Entitlements::class, new class($this) implements Entitlements
    {
        public function __construct(private object $test) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => $this->test->sitesBought]], null);
        }
    });
    $this->orgContext()->enter($this->alpha->id);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('crea fino alla quantità comprata e poi si ferma con un messaggio chiaro', function (): void {
    $service = app(SiteService::class);
    $service->create('Sito principale', Profile::Aps, 'alfa-sito');
    $service->create('Sito dei corsi', Profile::Asd, 'alfa-corsi');

    expect(fn () => $service->create('Terzo', Profile::Odv, 'alfa-terzo'))->toThrow(SiteError::class, 'comprende 2 siti');
    expect(Site::query()->count())->toBe(2);
});

it('non ammette un nome già preso da un altro sito o da un\'altra associazione', function (): void {
    app(SiteService::class)->create('Sito', Profile::Aps, 'comune');
    $beta = $this->beta;
    $alphaId = $this->alpha->id;

    $this->orgContext()->enter($beta->id);
    expect(fn () => app(SiteService::class)->create('Altro', Profile::Aps, 'comune'))->toThrow(SiteError::class, 'non è disponibile');
    $betaSlug = app(OrgDirectory::class)->slug($beta->id);
    $this->orgContext()->enter($alphaId);
    expect(fn () => app(SiteService::class)->create('Altro', Profile::Aps, (string) $betaSlug))->toThrow(SiteError::class);
    expect(app(OrgDirectory::class)->slugTaken('comune'))->toBeTrue();
});

it('ammette come nome lo slug della propria associazione, a un solo sito', function (): void {
    $slug = (string) app(OrgDirectory::class)->slug($this->alpha->id);
    app(SiteService::class)->create('Sito', Profile::Aps, $slug);

    expect(fn () => app(SiteService::class)->create('Secondo', Profile::Aps, $slug))->toThrow(SiteError::class);
});

it('rifiuta nomi non validi', function (string $bad): void {
    expect(fn () => app(SiteService::class)->create('Sito', Profile::Aps, $bad))->toThrow(SiteError::class);
})->with(['ab', 'Alfa-Sito', '-alfa', 'alfa.sito', 'a b c']);

it('cambia il nome una volta l\'anno, libera subito il vecchio e non lo rimanda', function (): void {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $service = app(SiteService::class);
    $site = $service->create('Sito', Profile::Aps, 'nome-uno');
    $service = app(SiteService::class);

    $site = $service->rename($site, 'nome-due');
    expect($site->subdomain)->toBe('nome-due')->and(app(OrgDirectory::class)->slugTaken('nome-uno'))->toBeFalse();

    expect(fn () => $service->rename($site, 'nome-tre'))->toThrow(SiteError::class, 'una volta l\'anno');

    Carbon::setTestNow('2027-12-03 10:00:00');
    expect($service->rename($site, 'nome-tre')->subdomain)->toBe('nome-tre');
});

it('non cambia il nome in uno già preso', function (): void {
    $service = app(SiteService::class);
    $service->create('Primo', Profile::Aps, 'primo-sito');
    $second = $service->create('Secondo', Profile::Aps, 'secondo-sito');

    expect(fn () => $service->rename($second, 'primo-sito'))->toThrow(SiteError::class);
    expect($second->fresh()?->subdomain)->toBe('secondo-sito');
});

it('tiene bloccato 12 mesi il nome di un sito cancellato', function (): void {
    Carbon::setTestNow('2026-12-02 10:00:00');
    $service = app(SiteService::class);
    $service->delete($service->create('Sito', Profile::Aps, 'vecchio-nome'));

    expect(app(OrgDirectory::class)->slugTaken('vecchio-nome'))->toBeTrue();
    Carbon::setTestNow('2027-12-03 10:00:00');
    expect(app(OrgDirectory::class)->slugTaken('vecchio-nome'))->toBeFalse();
    expect($service->create('Nuovo', Profile::Aps, 'vecchio-nome')->subdomain)->toBe('vecchio-nome');
});

it('cancella i dati del sito e libera i nomi con la cancellazione dei dati dell\'add-on', function (): void {
    app(SiteService::class)->create('Sito', Profile::Aps, 'da-cancellare');
    $data = app(SiteAddOnData::class);

    expect($data->count())->toBe(1)->and($data->purge())->toBe(1)->and(Site::query()->count())->toBe(0)
        ->and(app(OrgDirectory::class)->slugTaken('da-cancellare'))->toBeFalse();
});
