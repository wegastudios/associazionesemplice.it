<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\PublishService;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Support\Facades\DB;

// Segnalazione pubblica: senza accesso, solo per siti in linea, con trappola per i robot e senza dati personali.
beforeEach(function (): void {
    config(['saas.site.enabled' => true, 'saas.members_domain' => 'associazionesemplice.it']);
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
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-segnala');
    app(PublishService::class)->publish(Site::query()->findOrFail($this->site->id), 'Circolo Alfa');
});

it('mostra il modulo per un sito in linea e 404 per un nome sconosciuto', function (): void {
    $this->get('/segnala/alfa-segnala')->assertOk()->assertSee('Invia la segnalazione', false)->assertSee('<style>textarea{', false);
    $this->get('/segnala/non-esiste')->assertNotFound();
});

it('registra la segnalazione per lo staff, con l\'indirizzo della pagina', function (): void {
    $this->post('/segnala/alfa-segnala', ['note' => 'Contenuto ingannevole sulla pagina eventi.', 'pagina' => '/eventi/'])->assertOk()->assertSee('Grazie');

    $row = DB::connection('pgsql')->table('core.site_reports')->where('site_id', $this->site->id)->first();
    expect($row)->not->toBeNull()->and($row->url)->toBe('https://alfa-segnala.associazionesemplice.it/eventi/')->and($row->handled_at)->toBeNull();
});

it('scarta le segnalazioni troppo corte, col campo trappola compilato o con una pagina strana', function (): void {
    $this->post('/segnala/alfa-segnala', ['note' => 'no'])->assertSessionHasErrors('note');
    $this->post('/segnala/alfa-segnala', ['note' => 'Contenuto ingannevole davvero.', 'website' => 'http://spam'])->assertSessionHasErrors('website');
    $this->post('/segnala/alfa-segnala', ['note' => 'Contenuto ingannevole davvero.', 'pagina' => 'https://altro.it/x'])->assertOk();

    $row = DB::connection('pgsql')->table('core.site_reports')->where('site_id', $this->site->id)->first();
    expect($row->url)->toBe('https://alfa-segnala.associazionesemplice.it/');
});

it('il sito pubblicato ha il link «Segnala questo sito» verso il modulo', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    $this->get('http://alfa-segnala.associazionesemplice.it/')->assertOk()->assertSee('Segnala questo sito', false)->assertSee('/segnala/alfa-segnala', false);
});
