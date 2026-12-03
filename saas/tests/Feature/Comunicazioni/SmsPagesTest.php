<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Services\SmsService;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\ConsentChannel;
use App\Modules\Soci\Contracts\ConsentSource;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\ConsentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// Pagine degli SMS ai gruppi: dati inventati.

beforeEach(function (): void {
    config(['saas.communications.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($this->alfa->id) implements Entitlements
    {
        public function __construct(private string $orgId) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, $orgId === $this->orgId ? ['communications' => []] : [], null, null, 'media');
        }
    });
});

it('senza pacchetto le pagine SMS non esistono', function (): void {
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null, null, 'media');
        }
    });
    $this->actingAs($this->anna)->get('/gestionale/comunicazioni/sms')->assertNotFound();
});

it('salva il fornitore senza mai rimandare le chiavi alla pagina', function (): void {
    $this->actingAs($this->anna)->withSession(['auth.password_confirmed_at' => time()])->post('/gestionale/comunicazioni/sms/impostazioni', [
        'provider' => 'brevo', 'sender' => 'Alfa', 'keys' => ['sms_brevo_key' => 'chiave-segreta'],
    ])->assertSessionHasNoErrors();

    $response = $this->actingAs($this->anna)->get('/gestionale/comunicazioni/sms')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Comunicazioni/Sms')->where('settings.provider', 'brevo')->where('settings.ready', true)->where('settings.keys.sms_brevo_key', true)->has('providers', 2));
    expect($response->getContent())->not->toContain('chiave-segreta');

    $this->actingAs($this->anna)->withSession(['auth.password_confirmed_at' => time()])->post('/gestionale/comunicazioni/sms/impostazioni', ['provider' => 'boh', 'sender' => 'Alfa'])->assertSessionHasErrors('sms');
});

it('prova il collegamento e manda un SMS al gruppo con consenso', function (): void {
    Queue::fake();
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake(['*api.brevo.com/*' => Http::response(['plan' => [['type' => 'sms', 'credits' => 75]]], 200)]);
    $this->actingAs($this->anna)->withSession(['auth.password_confirmed_at' => time()])->post('/gestionale/comunicazioni/sms/impostazioni', ['provider' => 'brevo', 'sender' => 'Alfa', 'keys' => ['sms_brevo_key' => 'k']]);
    $this->actingAs($this->anna)->post('/gestionale/comunicazioni/sms/collegamento')->assertSessionHas('status', 'Collegamento riuscito. Crediti: 75.');

    $this->orgContext()->run($this->alfa->id, function (): void {
        app(OrgSettings::class)->set('ente.email', 'segreteria@alfa.example');
        app(OrgSettings::class)->set('ente.phone', '06 1234567');
        $p = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'phone' => '333 1234567']);
        app(ConsentService::class)->set($p->id, ConsentChannel::Sms, true, ConsentSource::Paper);
    });

    $response = $this->actingAs($this->anna)->post('/gestionale/comunicazioni/sms', ['body' => 'Ciao {nome}', 'audience' => 'all']);
    $response->assertSessionHasNoErrors()->assertRedirect();
    $id = basename((string) $response->headers->get('Location'));

    $this->actingAs($this->anna)->get("/gestionale/comunicazioni/{$id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Comunicazioni/Dettaglio')->where('broadcast.channel', 'sms')->where('broadcast.total', 1));
    $this->actingAs($this->anna)->get('/gestionale/comunicazioni/sms')->assertInertia(fn (Assert $page) => $page->has('broadcasts', 1)->where('broadcasts.0.total', 1));
    expect(SmsService::providers())->toHaveKeys(['brevo', 'twilio']);
});
