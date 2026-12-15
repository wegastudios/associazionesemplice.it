<?php

declare(strict_types=1);

use App\Modules\Core\Console\MigrateAllCommand;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use Illuminate\Support\Facades\DB;

// Nella demo il sito si crea e si modifica, ma non si pubblica né si collega a niente; l'azzeramento notturno lo elimina.
beforeEach(function (): void {
    config(['saas.site.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 1]], null, null, 'media');
        }
    });
    demoOn();
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'Prova', 'profile' => 'aps', 'subdomain' => 'alfa-demo'])->assertSessionHasNoErrors();
    $this->site = fn (): Site => $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole());
    $this->base = '/gestionale/sito/'.($this->site)()->id;
});

it('nella demo il sito si crea e il percorso guidato funziona', function (): void {
    $this->post($this->base.'/percorso/proposte')->assertSessionHasNoErrors();
    $this->put($this->base.'/questionario', ['brief' => []])->assertSessionHasNoErrors();
    $this->delete($this->base.'/percorso')->assertSessionHasNoErrors();

    expect(($this->site)()->wizard)->toBeNull();
});

it('nella demo il sito non si pubblica e non si collega a niente', function (string $method, string $path): void {
    $this->$method($this->base.$path)->assertSessionHasErrors(['ledger' => DemoScale::CHANGE_OFF]);

    expect(($this->site)()->status)->toBe('draft');
})->with([
    'pubblica' => ['put', '/pubblica'],
    'ritira' => ['put', '/ritira'],
    'indirizzo' => ['put', '/dominio'],
    'statistiche' => ['put', '/statistiche'],
    'whatsapp' => ['put', '/whatsapp'],
    'servizio esterno' => ['put', '/servizi/mappe'],
    'servizio con il nome di una scrittura permessa' => ['put', '/servizi/testo'],
    'script' => ['post', '/moduli'],
    'immagine generata' => ['post', '/immagini/genera'],
    'trasparenza' => ['put', '/trasparenza'],
    'logo' => ['post', '/logo'],
]);

it('nella demo i testi del sito non accettano link', function (): void {
    $this->put($this->base.'/testo', ['value' => 'Scrivici su https://example.com'])->assertSessionHasErrors(['ledger' => DemoScale::NO_LINKS]);
});

it('l\'azzeramento della demo butta via siti e indirizzi: ricrea da zero i loro schemi', function (): void {
    expect((new ReflectionClassConstant(MigrateAllCommand::class, 'SCHEMAS'))->getValue())->toContain('sites', 'core')
        ->and(DB::selectOne("SELECT to_regclass('sites.sites') IS NOT NULL AND to_regclass('core.site_names') IS NOT NULL AS ok")->ok)->toBeTrue();
});
