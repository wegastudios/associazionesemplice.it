<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// Pagine della newsletter: dati inventati.

beforeEach(function (): void {
    config(['saas.communications.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['communications' => []], null, null, 'media');
        }
    });
});

it('salva il fornitore, mostra le liste e sceglie quella giusta, senza mai rimandare le chiavi', function (): void {
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake([
        '*api.brevo.com/v3/contacts/lists?*' => Http::response(['lists' => [['id' => 7, 'name' => 'Soci']]], 200),
        '*api.brevo.com/v3/account' => Http::response('{}', 200),
    ]);

    $this->actingAs($this->anna)->withSession(['auth.password_confirmed_at' => time()])->post('/gestionale/comunicazioni/newsletter/impostazioni', ['provider' => 'brevo', 'keys' => ['newsletter_brevo_key' => 'chiave-segreta']])
        ->assertSessionHasNoErrors()->assertRedirect('/gestionale/comunicazioni/newsletter?liste=1');

    $response = $this->actingAs($this->anna)->get('/gestionale/comunicazioni/newsletter?liste=1')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Comunicazioni/Newsletter')->where('settings.provider', 'brevo')->where('settings.ready', false)->where('settings.keys.newsletter_brevo_key', true)
        ->has('lists', 1)->where('lists.0.id', '7')->has('providers', 2));
    expect($response->getContent())->not->toContain('chiave-segreta');

    $this->actingAs($this->anna)->post('/gestionale/comunicazioni/newsletter/lista', ['list' => '99'])->assertSessionHasErrors('newsletter');
    $this->actingAs($this->anna)->post('/gestionale/comunicazioni/newsletter/lista', ['list' => '7'])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->get('/gestionale/comunicazioni/newsletter')->assertInertia(fn (Assert $page) => $page->where('settings.ready', true)->where('settings.list', '7')->has('lists', 0));

    $this->actingAs($this->anna)->post('/gestionale/comunicazioni/newsletter/collegamento')->assertSessionHas('status', 'Brevo: connessione riuscita.');
    $this->actingAs($this->anna)->withSession(['auth.password_confirmed_at' => time()])->post('/gestionale/comunicazioni/newsletter/impostazioni', ['provider' => 'boh'])->assertSessionHasErrors('newsletter');
});

it('link per aprire Brevo: quello normale di partenza, quello affiliato solo se impostato e in https', function (): void {
    $page = fn () => $this->actingAs($this->anna)->get('/gestionale/comunicazioni/newsletter')->assertOk();

    $page()->assertInertia(fn (Assert $p) => $p->where('brevo.url', 'https://www.brevo.com/')->where('brevo.affiliate', false));

    config(['partner.brevo_url' => ' https://get.brevo.com/esempio ']);
    $page()->assertInertia(fn (Assert $p) => $p->where('brevo.url', 'https://get.brevo.com/esempio')->where('brevo.affiliate', true));

    config(['partner.brevo_url' => 'javascript:alert(1)']);
    $page()->assertInertia(fn (Assert $p) => $p->where('brevo.url', 'https://www.brevo.com/')->where('brevo.affiliate', false));
});
