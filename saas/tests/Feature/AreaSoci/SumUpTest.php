<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Payments\GatewayUnknown;
use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Payments\SumUpGateway;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// SumUp nei pagamenti online dei soci: chiavi e nomi inventati, SumUp simulato (nessuna rete).

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-15 10:00:00'));
    config(['saas.sumup.enabled' => true]); // interruttore di rilascio: di partenza spento
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Delta');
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
function supFake(array $stubs): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake($stubs);
}

function supStaff(object $test): object
{
    return $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()]);
}

/** Salva codice e chiave di SumUp (finti) e attiva il metodo sul conto di cassa. */
function supConnect(object $test): void
{
    supStaff($test)->put('/gestionale/pagamenti-online', ['sumup_enabled' => true, 'sumup_merchant_code' => 'MFINTO123', 'sumup_api_key' => 'sup_sk_chiave-finta', 'account_id' => $test->cash])->assertSessionHas('status');
}

function supMemberCookie(object $test): string
{
    $link = (string) supStaff($test)->postJson("/gestionale/soci/{$test->anna->id}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));

    return (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
}

/** @return array<string, mixed> */
function supStubs(array $more = []): array
{
    return ['*/v0.1/merchants/MFINTO123' => Http::response(['merchant_code' => 'MFINTO123'])] + $more;
}

/** Il socio avvia il pagamento SumUp di tutte le voci dovute: id del pagamento e importo. */
function supPay(object $test, string $cookie): array
{
    $keys = app(OrgContext::class)->run($test->org->id, fn () => array_column(app(OnlinePayments::class)->dues([$test->anna->id]), 'key'));
    $test->withUnencryptedCookie('as_socio', $cookie)->post($test->host.'/area/paga', ['keys' => $keys, 'provider' => 'sumup'])->assertRedirect('https://checkout.sumup.com/pay/chk-1');
    $p = app(OrgContext::class)->run($test->org->id, fn () => app(OnlinePayments::class)->list(null)[0]);

    return [$p['id'], $p['amount_cents']];
}

it('salva la chiave di SumUp cifrata, la prova e non la riporta mai al browser', function (): void {
    supFake(supStubs());
    supConnect($this);

    $this->orgContext()->run($this->org->id, function (): void {
        $raw = (string) json_encode(DB::table('app.payment_settings')->first());
        expect($raw)->not->toContain('sup_sk_chiave-finta')->and(app(OnlinePayments::class)->providers())->toBe(['sumup']);
    });
    $this->get('/gestionale/pagamenti-online')->assertOk()->assertInertia(fn (Assert $page) => $page->component('AreaSoci/PagamentiOnline')
        ->where('settings.sumup_api_key_set', true)->where('settings.sumup_merchant_code', 'MFINTO123')->missing('settings.sumup_api_key')->where('settings.ready', ['sumup']));

    supStaff($this)->post('/gestionale/pagamenti-online/prova/sumup')->assertSessionHas('status');
    $tested = false;
    foreach (Http::recorded() as [$request]) {
        $tested = $tested || ($request->method() === 'GET' && str_ends_with($request->url(), '/v0.1/merchants/MFINTO123') && $request->hasHeader('Authorization', 'Bearer sup_sk_chiave-finta'));
    }
    expect($tested)->toBeTrue();

    // Chi non può cambiare le impostazioni non le cambia; salvare chiede la password; togliere la chiave spegne il metodo.
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $this->actingAs($op)->withSession(['auth.password_confirmed_at' => time()])->put('/gestionale/pagamenti-online', ['sumup_enabled' => false])->assertForbidden();
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->providers())->toBe(['sumup']));
    supStaff($this)->put('/gestionale/pagamenti-online', ['sumup_enabled' => true, 'sumup_merchant_code' => 'MFINTO123', 'account_id' => $this->cash, 'forget' => ['sumup_api_key']])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->providers())->toBe([]));
});

it('al ritorno da SumUp pagato registra le voci in prima nota con la ricevuta, una volta sola', function (): void {
    supFake(supStubs(['*/v0.1/checkouts' => Http::response(['id' => 'chk-1', 'hosted_checkout_url' => 'https://checkout.sumup.com/pay/chk-1']),
        '*/v0.1/checkouts/chk-1' => Http::response(['id' => 'chk-1', 'status' => 'PAID', 'amount' => 25.0, 'currency' => 'EUR'])]));
    supConnect($this);
    $cookie = supMemberCookie($this);
    [$id, $amount] = supPay($this, $cookie);

    $created = null;
    foreach (Http::recorded() as [$request]) {
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/v0.1/checkouts')) {
            $created = $request;
        }
    }
    expect($created)->toBeInstanceOf(HttpRequest::class)
        ->and($created['checkout_reference'])->toBe($id)->and($created['merchant_code'])->toBe('MFINTO123')->and($created['currency'])->toBe('EUR')
        ->and((int) round((float) $created['amount'] * 100))->toBe($amount)->and($created['redirect_url'])->toBe($this->host.'/area/pagamenti/'.$id.'/esito');
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->find($id))->toMatchArray(['provider' => 'sumup', 'status' => 'pending', 'provider_ref' => 'chk-1']));

    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/pagamenti/'.$id.'/esito')
        ->assertInertia(fn (Assert $page) => $page->component('AreaSoci/Esito')->where('payment.status', 'settled'));
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/pagamenti/'.$id.'/esito')->assertOk();
    $this->orgContext()->run($this->org->id, function (): void {
        expect(Transaction::query()->where('method', 'sumup')->count())->toBe(1)->and(app(MembershipService::class)->isActive($this->anna->id))->toBeTrue();
    });
    // Il rimborso di un pagamento SumUp non parte da qui.
    supStaff($this)->post('/gestionale/pagamenti-online/'.$id.'/rimborso', ['reason' => 'Errore'])->assertSessionHasErrors('ledger');
});

it('un pagamento SumUp scaduto si segna non riuscito', function (): void {
    supFake(supStubs(['*/v0.1/checkouts' => Http::response(['id' => 'chk-1', 'hosted_checkout_url' => 'https://checkout.sumup.com/pay/chk-1']),
        '*/v0.1/checkouts/chk-1' => Http::sequence()->push(['id' => 'chk-1', 'status' => 'PENDING'])->push(['id' => 'chk-1', 'status' => 'EXPIRED'])]));
    supConnect($this);
    $cookie = supMemberCookie($this);
    [$id] = supPay($this, $cookie);

    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/pagamenti/'.$id.'/esito')
        ->assertInertia(fn (Assert $page) => $page->where('payment.status', 'pending'));
    cache()->forget('online-payment-check|'.$id);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/pagamenti/'.$id.'/esito')
        ->assertInertia(fn (Assert $page) => $page->where('payment.status', 'failed'));
});

it('un errore di SumUp alla creazione non lascia il pagamento a metà e non riporta la chiave', function (): void {
    supFake(supStubs(['*/v0.1/checkouts' => Http::response(['message' => 'guasto con sup_sk_chiave-finta'], 500)]));
    supConnect($this);
    $cookie = supMemberCookie($this);
    $keys = $this->orgContext()->run($this->org->id, fn () => array_column(app(OnlinePayments::class)->dues([$this->anna->id]), 'key'));
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/paga', ['keys' => $keys, 'provider' => 'sumup'])->assertSessionHasErrors('ledger');
    $this->orgContext()->run($this->org->id, function (): void {
        expect(array_column(app(OnlinePayments::class)->list(null), 'status'))->toBe(['failed'])
            ->and((string) json_encode(DB::table('app.online_payments')->get()))->not->toContain('sup_sk_chiave-finta');
    });
});

it('le regole di SumUp: importo in euro, stati, valuta diversa e rifiuti con parole nostre', function (): void {
    $payload = SumUpGateway::checkoutPayload([['label' => 'Quota 2026', 'amount_cents' => 2500], ['label' => 'Donazione', 'amount_cents' => 105, 'donation' => true]], 'pay-9', 'MFINTO123', 'https://x.example/esito', 'Circolo Delta');
    expect($payload['amount'])->toBe(26.05)->and($payload['checkout_reference'])->toBe('pay-9')->and($payload['hosted_checkout'])->toBe(['enabled' => true])
        ->and(SumUpGateway::isPaid(['status' => 'paid']))->toBeTrue()->and(SumUpGateway::isPaid(['status' => 'PENDING']))->toBeFalse()
        ->and(SumUpGateway::isFailed(['status' => 'FAILED']))->toBeTrue()->and(SumUpGateway::paidEurCents(['amount' => 26.05, 'currency' => 'EUR']))->toBe(2605)
        ->and(SumUpGateway::paidEurCents(['amount' => 26.05, 'currency' => 'USD']))->toBe(0);

    supFake(['*' => Http::response(['message' => 'testo del fornitore'], 401)]);
    $gateway = app(SumUpGateway::class);
    $message = '';
    try {
        $gateway->test('sup_sk_chiave-finta', 'MFINTO123');
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }
    expect($message)->toBe('SumUp: la chiave non è stata accettata.');
    supFake(['*' => Http::response(['message' => 'errore con sup_sk_chiave-finta '.str_repeat('x', 300)], 400)]);
    try {
        $gateway->test('sup_sk_chiave-finta', 'MFINTO123');
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }
    expect($message)->not->toContain('sup_sk_chiave-finta')->and(mb_strlen($message))->toBeLessThanOrEqual(160);
});

it('chi paga su SumUp e chiude la pagina viene registrato dall\'avviso di SumUp, riletto dal server; un avviso falso non registra nulla', function (): void {
    supFake(supStubs(['*/v0.1/checkouts' => Http::response(['id' => 'chk-1', 'hosted_checkout_url' => 'https://checkout.sumup.com/pay/chk-1']),
        '*/v0.1/checkouts/chk-1' => Http::sequence()->push(['id' => 'chk-1', 'status' => 'PENDING'])->push(['id' => 'chk-1', 'status' => 'PAID', 'amount' => 25.0, 'currency' => 'EUR'])]));
    supConnect($this);
    $cookie = supMemberCookie($this);
    [$id] = supPay($this, $cookie);
    $created = null;
    foreach (Http::recorded() as [$request]) {
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/v0.1/checkouts')) {
            $created = $request;
        }
    }
    expect($created['return_url'])->toBe($this->host.'/area/webhook/sumup');

    // Id che non è nostro o vuoto: niente. Ancora in attesa: l'avviso da solo non basta.
    $this->postJson($this->host.'/area/webhook/sumup', ['id' => 'inventato'])->assertOk();
    $this->postJson($this->host.'/area/webhook/sumup', [])->assertOk();
    $this->postJson($this->host.'/area/webhook/sumup', ['event_type' => 'checkout.status.changed', 'id' => 'chk-1', 'status' => 'PAID'])->assertOk();
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->find($id)['status'])->toBe('pending')->and(Transaction::query()->where('method', 'sumup')->count())->toBe(0));

    // SumUp conferma: registrato una volta sola, anche se l'avviso arriva due volte.
    cache()->forget('online-payment-check|'.$id);
    $this->postJson($this->host.'/area/webhook/sumup', ['id' => 'chk-1'])->assertOk();
    cache()->forget('online-payment-check|'.$id);
    $this->postJson($this->host.'/area/webhook/sumup', ['id' => 'chk-1'])->assertOk();
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->find($id)['status'])->toBe('settled')->and(Transaction::query()->where('method', 'sumup')->count())->toBe(1));
});

it('il controllo ogni 15 minuti rilegge i pagamenti SumUp in attesa da più di 10 minuti, non gli altri', function (): void {
    supFake(supStubs(['*/v0.1/checkouts' => Http::response(['id' => 'chk-1', 'hosted_checkout_url' => 'https://checkout.sumup.com/pay/chk-1']),
        '*/v0.1/checkouts/chk-1' => Http::response(['id' => 'chk-1', 'status' => 'PAID', 'amount' => 25.0, 'currency' => 'EUR'])]));
    supConnect($this);
    $cookie = supMemberCookie($this);
    [$id] = supPay($this, $cookie);

    // Troppo recente: non si rilegge.
    $this->orgContext()->run($this->org->id, fn () => DB::table('app.online_payments')->where('id', $id)->update(['created_at' => now()->subMinutes(2)]));
    expect(Artisan::call('saas:sumup:check-pending'))->toBe(0);
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->find($id)['status'])->toBe('pending'));

    // Il pagamento «nasce» 11 minuti fa (created_at lo scrive il database con l'ora vera, il test viaggia nel tempo).
    $this->orgContext()->run($this->org->id, fn () => DB::table('app.online_payments')->where('id', $id)->update(['created_at' => now()->subMinutes(11)]));
    expect(Artisan::call('saas:sumup:check-pending'))->toBe(0);
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->find($id)['status'])->toBe('settled')->and(Transaction::query()->where('method', 'sumup')->count())->toBe(1));

    // Una seconda passata non registra niente di nuovo.
    expect(Artisan::call('saas:sumup:check-pending'))->toBe(0);
    $this->orgContext()->run($this->org->id, fn () => expect(Transaction::query()->where('method', 'sumup')->count())->toBe(1));
});

it('se SumUp non risponde: messaggio nostro in creazione, ritorno e prova, mai un errore 500 né la chiave', function (): void {
    supFake(['*' => static fn () => throw new ConnectionException('cURL error 28: timeout su https://api.sumup.com con sup_sk_chiave-finta')]);
    $gateway = app(SumUpGateway::class);
    foreach ([
        fn () => $gateway->createCheckout('sup_sk_chiave-finta', ['amount' => 1]),
        fn () => $gateway->retrieveCheckout('sup_sk_chiave-finta', 'chk-1'),
        fn () => $gateway->test('sup_sk_chiave-finta', 'MFINTO123'),
    ] as $call) {
        $message = '';
        try {
            $call();
        } catch (GatewayUnknown $e) {
            $message = $e->getMessage();
        }
        expect($message)->toBe('SumUp non risponde: riprova tra qualche minuto.');
    }
});

it('con l\'interruttore spento SumUp non si offre e non si configura, ma un pagamento già avviato si registra lo stesso', function (): void {
    supFake(supStubs(['*/v0.1/checkouts' => Http::response(['id' => 'chk-1', 'hosted_checkout_url' => 'https://checkout.sumup.com/pay/chk-1']),
        '*/v0.1/checkouts/chk-1' => Http::response(['id' => 'chk-1', 'status' => 'PAID', 'amount' => 25.0, 'currency' => 'EUR'])]));
    supConnect($this);
    $switch = function (bool $on): void {
        config(['saas.sumup.enabled' => $on]);
        // Il pacchetto finto di prova è un'istanza «per richiesta»: si rimette dopo aver dimenticato le altre.
        $fake = app(Entitlements::class);
        app()->forgetScopedInstances();
        app()->instance(Entitlements::class, $fake);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController(); // i controller già costruiti tengono le istanze di prima
        }
    };

    // La parte del gestionale si controlla prima delle richieste del socio, che cambiano sottodominio.
    $switch(false);
    $this->orgContext()->run($this->org->id, fn () => expect(app(OnlinePayments::class)->providers())->toBe([]));
    supStaff($this)->get('/gestionale/pagamenti-online')->assertOk()->assertInertia(fn (Assert $p) => $p->where('sumupOn', false)->where('settings.ready', []));
    supStaff($this)->post('/gestionale/pagamenti-online/prova/sumup')->assertNotFound();
    // Salvare le altre impostazioni non cambia quelle di SumUp.
    supStaff($this)->put('/gestionale/pagamenti-online', ['sumup_enabled' => false, 'sumup_merchant_code' => 'ALTRO1', 'sumup_api_key' => 'sup_sk_altra', 'account_id' => $this->cash])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(OnlinePayments::class)->settings();
        expect($s?->sumup_enabled)->toBeTrue()->and($s?->sumup_merchant_code)->toBe('MFINTO123')->and($s?->sumup_api_key)->toBe('sup_sk_chiave-finta');
    });

    $switch(true);
    $cookie = supMemberCookie($this);
    [$id] = supPay($this, $cookie); // avviato con l'interruttore acceso
    $switch(false);

    $keys = $this->orgContext()->run($this->org->id, fn () => array_column(app(OnlinePayments::class)->dues([$this->anna->id]), 'key'));
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/paga', ['keys' => $keys, 'provider' => 'sumup'])->assertSessionHasErrors('ledger');
    // Il pagamento già partito si chiude.
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/pagamenti/'.$id.'/esito')
        ->assertInertia(fn (Assert $page) => $page->where('payment.status', 'settled'));
});
