<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Jobs\SettleOnlinePayment;
use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Payments\SatispayRules;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// Satispay nei pagamenti online dei soci: chiavi e nomi inventati, Satispay simulato (nessuna rete).

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-15 10:00:00'));
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Gamma');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    [$this->anna, $this->cash] = $this->orgContext()->run($this->org->id, function (): array {
        app(OrgSettings::class)->set(MembershipService::DEFAULT_FEE, 2500);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);

        return [$anna, Account::query()->sole()->id];
    });
});

/** @param  array<string, mixed>  $stubs */
function satFake(array $stubs): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake($stubs);
}

function satStaff(object $test): object
{
    return $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()]);
}

/** Collega Satispay (codice finto) e lo attiva sul conto di cassa. Le risposte finte le prepara chi chiama. */
function satConnect(object $test, bool $live = false): void
{
    satStaff($test)->post('/gestionale/pagamenti-online/satispay/collega', ['token' => 'ABC123', 'live' => $live])->assertSessionHas('status');
    satStaff($test)->put('/gestionale/pagamenti-online', ['satispay_enabled' => true, 'satispay_live' => $live, 'account_id' => $test->cash])->assertSessionHas('status');
}

function satMemberCookie(object $test): string
{
    $link = (string) satStaff($test)->postJson("/gestionale/soci/{$test->anna->id}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));

    return (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
}

/** @return array<string, mixed> */
function satStubs(array $more = []): array
{
    return ['*/g_business/v1/authentication_keys' => Http::response(['key_id' => 'key-1'])] + $more;
}

/** Il socio avvia il pagamento Satispay di tutte le voci dovute: id del pagamento e importo. */
function satPay(object $test, string $cookie): array
{
    $keys = app(OrgContext::class)->run($test->org->id, fn () => array_column(app(OnlinePayments::class)->dues([$test->anna->id]), 'key'));
    $test->withUnencryptedCookie('as_socio', $cookie)->post($test->host.'/area/paga', ['keys' => $keys, 'provider' => 'satispay'])->assertRedirect('https://online.satispay.com/pay/pay-1');
    $p = app(OrgContext::class)->run($test->org->id, fn () => app(OnlinePayments::class)->list(null)[0]);

    return [$p['id'], $p['amount_cents']];
}

it('collega Satispay con il codice, salva la chiave cifrata e firma le richieste', function (): void {
    satFake(satStubs(['*/wally-services/protocol/tests/signature' => Http::response(['ok' => true])]));
    satConnect($this);

    $this->orgContext()->run($this->org->id, function (): void {
        $raw = (string) json_encode(DB::table('app.payment_settings')->first());
        expect($raw)->not->toContain('PRIVATE KEY')->and(app(OnlinePayments::class)->providers())->toBe(['satispay']);
    });
    $this->get('/gestionale/pagamenti-online')->assertOk()->assertInertia(fn (Assert $page) => $page->component('AreaSoci/PagamentiOnline')
        ->where('settings.satispay_connected', true)->missing('settings.satispay_private_key')->where('settings.ready', ['satispay']));

    satStaff($this)->post('/gestionale/pagamenti-online/prova/satispay')->assertSessionHas('status');
    $public = '';
    $sent = null;
    foreach (Http::recorded() as [$request]) {
        if (str_ends_with($request->url(), '/authentication_keys')) {
            $public = (string) $request['public_key'];
            expect($request['token'])->toBe('ABC123');
        } elseif (str_ends_with($request->url(), '/protocol/tests/signature')) {
            $sent = $request;
        }
    }
    expect($sent)->toBeInstanceOf(HttpRequest::class);
    $auth = (string) $sent->header('Authorization')[0];
    preg_match('/signature="([^"]+)"/', $auth, $m);
    $string = SatispayRules::signingString('POST', '/wally-services/protocol/tests/signature', 'staging.authservices.satispay.com', (string) $sent->header('Date')[0], (string) $sent->header('Digest')[0]);
    expect($auth)->toContain('keyId="key-1"')->and($sent->header('Digest')[0])->toBe(SatispayRules::digest($sent->body()))
        ->and(openssl_verify($string, (string) base64_decode($m[1] ?? ''), $public, OPENSSL_ALGO_SHA256))->toBe(1);

    // Chi non può cambiare le impostazioni non collega nulla.
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $this->actingAs($op)->withSession(['auth.password_confirmed_at' => time()])->post('/gestionale/pagamenti-online/satispay/collega', ['token' => 'ABC123'])->assertForbidden();
    // Scollegare toglie la chiave e il metodo sparisce.
    satStaff($this)->put('/gestionale/pagamenti-online', ['satispay_enabled' => true, 'account_id' => $this->cash, 'forget' => ['satispay_private_key']])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->providers())->toBe([]));
});

it('paga con Satispay: l\'avviso non si crede, si rilegge il pagamento, e si registra una volta sola', function (): void {
    $accepted = fn (int $cents): array => ['id' => 'pay-1', 'status' => 'ACCEPTED', 'amount_unit' => $cents, 'currency' => 'EUR'];
    satFake(satStubs(['*/g_business/v1/payments' => Http::response(['id' => 'pay-1', 'redirect_url' => 'https://online.satispay.com/pay/pay-1']),
        '*/g_business/v1/payments/pay-1' => Http::sequence()->push(['id' => 'pay-1', 'status' => 'PENDING'])->push($accepted(1000))]));
    satConnect($this);
    $cookie = satMemberCookie($this);
    [$id, $amount] = satPay($this, $cookie);

    $created = null;
    foreach (Http::recorded() as [$request]) {
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/g_business/v1/payments')) {
            $created = $request;
        }
    }
    expect($created)->toBeInstanceOf(HttpRequest::class)
        ->and($created['amount_unit'])->toBe($amount)->and($created['external_code'])->toBe($id)
        ->and($created['callback_url'])->toBe($this->host.'/area/webhook/satispay?payment_id={uuid}')
        ->and($created['redirect_url'])->toBe($this->host.'/area/pagamenti/'.$id.'/esito');
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->find($id))->toMatchArray(['provider' => 'satispay', 'status' => 'pending', 'provider_ref' => 'pay-1']));

    Queue::fake([SettleOnlinePayment::class]);
    // Un identificativo che non è nostro, o vuoto: niente da fare, nessuna chiamata a Satispay.
    $this->get($this->host.'/area/webhook/satispay?payment_id=sconosciuto')->assertOk();
    $this->get($this->host.'/area/webhook/satispay')->assertOk();
    Queue::assertNothingPushed();
    // Pagamento ancora in attesa: l'avviso non basta.
    $this->get($this->host.'/area/webhook/satispay?payment_id=pay-1')->assertOk();
    Queue::assertNothingPushed();
    // Accettato, ma per un importo diverso: va in coda e il pagamento diventa «da controllare».
    cache()->forget('online-payment-check|'.$id);
    $this->get($this->host.'/area/webhook/satispay?payment_id=pay-1')->assertOk();
    Queue::assertPushed(SettleOnlinePayment::class, 1);
    $job = Queue::pushed(SettleOnlinePayment::class)->first();
    app(OrgContext::class)->run($this->org->id, fn () => $job->handle(app(OnlinePayments::class)));
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->find($id))->toMatchArray(['status' => 'review'])
        ->and(app(OnlinePayments::class)->find($id)['error'] ?? '')->toContain('25,00 €'));
});

it('al ritorno dal pagamento Satispay accettato registra le voci in prima nota con la ricevuta', function (): void {
    satFake(satStubs(['*/g_business/v1/payments' => Http::response(['id' => 'pay-1', 'redirect_url' => 'https://online.satispay.com/pay/pay-1']),
        '*/g_business/v1/payments/pay-1' => Http::response(['id' => 'pay-1', 'status' => 'ACCEPTED', 'amount_unit' => 2500, 'currency' => 'EUR'])]));
    satConnect($this);
    $cookie = satMemberCookie($this);
    [$id] = satPay($this, $cookie);

    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/pagamenti/'.$id.'/esito')
        ->assertInertia(fn (Assert $page) => $page->component('AreaSoci/Esito')->where('payment.status', 'settled'));
    $this->orgContext()->run($this->org->id, function (): void {
        expect(Transaction::query()->where('method', 'satispay')->count())->toBe(1)->and(app(MembershipService::class)->isActive($this->anna->id))->toBeTrue();
    });
    // Il rimborso di un pagamento Satispay non parte da qui: si fa dall'app di Satispay.
    satStaff($this)->post('/gestionale/pagamenti-online/'.$id.'/rimborso', ['reason' => 'Errore'])->assertSessionHasErrors('ledger');
});

it('Satispay annullato o scaduto segna il pagamento non riuscito', function (): void {
    satFake(satStubs(['*/g_business/v1/payments' => Http::response(['id' => 'pay-1', 'redirect_url' => 'https://online.satispay.com/pay/pay-1']),
        '*/g_business/v1/payments/pay-1' => Http::response(['id' => 'pay-1', 'status' => 'CANCELED'])]));
    satConnect($this);
    $cookie = satMemberCookie($this);
    [$id] = satPay($this, $cookie);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/pagamenti/'.$id.'/esito')
        ->assertInertia(fn (Assert $page) => $page->where('payment.status', 'failed'));
});

it('un errore di Satispay alla creazione non lascia il pagamento a metà', function (): void {
    satFake(satStubs(['*/g_business/v1/payments' => Http::response(['message' => 'guasto'], 500)]));
    satConnect($this);
    $cookie = satMemberCookie($this);
    $keys = $this->orgContext()->run($this->org->id, fn () => array_column(app(OnlinePayments::class)->dues([$this->anna->id]), 'key'));
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/paga', ['keys' => $keys, 'provider' => 'satispay'])->assertSessionHasErrors('ledger');
    $this->orgContext()->run($this->org->id, fn () => expect(array_column(app(OnlinePayments::class)->list(null), 'status'))->toBe(['failed']));
});

it('Satispay dal vero chiede https', function (): void {
    satFake(satStubs());
    satConnect($this, live: true);
    $cookie = satMemberCookie($this);
    $keys = $this->orgContext()->run($this->org->id, fn () => array_column(app(OnlinePayments::class)->dues([$this->anna->id]), 'key'));
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/paga', ['keys' => $keys, 'provider' => 'satispay'])->assertSessionHasErrors('ledger');
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->list(null))->toBe([]));
});

it('il codice di attivazione sbagliato non collega nulla', function (): void {
    satFake(['*/g_business/v1/authentication_keys' => Http::response(['message' => 'codice non valido'], 400)]);
    satStaff($this)->post('/gestionale/pagamenti-online/satispay/collega', ['token' => 'SBAGLIATO'])->assertSessionHasErrors('ledger');
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->providers())->toBe([]));
});

it('se Satispay non risponde il collegamento dà un messaggio leggibile, non un errore del server', function (): void {
    satFake(['*/g_business/v1/authentication_keys' => Http::failedConnection()]);
    satStaff($this)->post('/gestionale/pagamenti-online/satispay/collega', ['token' => 'ABC123'])
        ->assertSessionHasErrors(['ledger' => 'Satispay non risponde: riprova tra qualche minuto.']);
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->providers())->toBe([]));
});

it('il testo d\'errore di Satispay non si riporta così com\'è: 401 tradotto, il resto tagliato', function (): void {
    satFake(['*/g_business/v1/authentication_keys' => Http::response(['message' => 'invalid key id kid-123 '.str_repeat('x', 300)], 401)]);
    satStaff($this)->post('/gestionale/pagamenti-online/satispay/collega', ['token' => 'ABC123'])
        ->assertSessionHasErrors(['ledger' => 'Satispay: la chiave di firma non è più valida, ricollega Satispay']);

    satFake(['*/g_business/v1/authentication_keys' => Http::response(['message' => str_repeat('y', 300)], 400)]);
    satStaff($this)->post('/gestionale/pagamenti-online/satispay/collega', ['token' => 'ABC123'])->assertSessionHasErrors('ledger');
    expect(mb_strlen((string) session('errors')->first('ledger')))->toBeLessThanOrEqual(170);
});
