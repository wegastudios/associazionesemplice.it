<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Mail\PaymentRefunded;
use App\Modules\AreaSoci\Payments\ApplicationPaymentsService;
use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Payments\StripeWebhook;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Application;
use App\Modules\Soci\Services\ApplicationService;
use App\Modules\Soci\Services\MemberNotification;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Dati di prova inventati; Stripe è simulato.

beforeEach(function (): void {
    Notification::fake();
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Beta');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $this->cash = $this->orgContext()->run($this->org->id, function (): string {
        app(OrgSettings::class)->set(MembershipService::DEFAULT_FEE, 2500);

        return Account::query()->sole()->id;
    });
    Http::preventStrayRequests();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->put('/gestionale/pagamenti-online', [
        'stripe_enabled' => true, 'stripe_secret' => 'sk_test_finta123', 'stripe_webhook' => 'whsec_finto456', 'account_id' => $this->cash,
    ])->assertSessionHas('status');
});

function ctx(object $test): object
{
    return (fn () => $this->orgContext())->call($test);
}

/** Una domanda già confermata, come se chi l'ha scritta avesse aperto il link. @return string l'identificativo */
function confirmedApplication(object $test): string
{
    return ctx($test)->run($test->org->id, function (): string {
        expect(app(ApplicationService::class)->submit([
            'first_name' => 'Mario', 'last_name' => 'Rossi', 'email' => 'mario@example.com', 'phone' => '333 1234567', 'tax_code' => 'RSSMRA80A01H501U',
            'birth_date' => '1980-01-01', 'type' => 'ordinary', 'privacy_ok' => true,
        ], 'Circolo Beta'))->toBe([]);
        DB::table('app.applications')->where('unconfirmed', true)->update(['unconfirmed' => false, 'confirmed_at' => now(), 'confirm_hash' => null, 'confirm_expires_at' => null]);

        return Application::query()->sole()->id;
    });
}

function receivedMail(object $test, string $id, string $kind = 'received'): ?MemberNotification
{
    Notification::fake();
    ctx($test)->run($test->org->id, fn () => app(ApplicationService::class)->sendMail($id, $kind, 'Circolo Beta'));
    $sent = null;
    Notification::assertSentOnDemand(MemberNotification::class, function (MemberNotification $n) use (&$sent): bool {
        $sent = $n;

        return true;
    });

    return $sent;
}

function applicationPaid(object $test, string $id): string
{
    $mail = receivedMail($test, $id);
    $path = (string) parse_url((string) $mail?->actionUrl, PHP_URL_PATH);
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_a', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_a'])]);
    $test->post($path, ['provider' => 'stripe'])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_a');
    $payload = (string) json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_test_a', 'payment_status' => 'paid', 'amount_total' => 2500, 'currency' => 'eur']]]);
    $sign = ['HTTP_STRIPE_SIGNATURE' => StripeWebhook::header($payload, 'whsec_finto456', time()), 'CONTENT_TYPE' => 'application/json'];
    $test->call('POST', $test->host.'/area/webhook/stripe', [], [], [], $sign, $payload)->assertOk();

    return $path;
}

it('di partenza è spenta: nessun link nella ricevuta e la pagina non esiste', function (): void {
    $id = confirmedApplication($this);
    $mail = receivedMail($this, $id);
    expect($mail?->actionUrl)->toBeNull()->and($mail?->body)->not->toContain('quota');
    $token = ApplicationPaymentsService::token($id, time() + 3600);
    $this->get('/adesione/'.$this->org->slug.'/quota/'.$token)->assertNotFound();
});

it('accesa: la ricevuta porta il link firmato, la pagina mostra la quota e un link sbagliato o scaduto non vale', function (): void {
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set(ApplicationService::PAY_ONLINE, true));
    $id = confirmedApplication($this);
    $mail = receivedMail($this, $id);
    $path = (string) parse_url((string) $mail?->actionUrl, PHP_URL_PATH);
    expect($path)->toStartWith('/adesione/'.$this->org->slug.'/quota/')->and($mail?->body)->toContain('25,00 €')->and($mail?->body)->toContain('ti restituiamo la quota');

    $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->component('AreaSoci/AdesioneQuota')->where('amount', '25,00 €')->where('providers', ['stripe'])->where('paid', false));
    $this->get('/adesione/'.$this->org->slug.'/quota/'.ApplicationPaymentsService::token($id, time() - 10))->assertNotFound();
    $this->get('/adesione/'.$this->org->slug.'/quota/'.ApplicationPaymentsService::token((string) Illuminate\Support\Str::uuid(), time() + 3600))->assertNotFound();
    $this->get('/adesione/'.$this->org->slug.'/quota/'.str_replace('.', 'a', $path))->assertNotFound();
});

it('chi paga resta trattenuto fino alla decisione; accolta, la quota entra in prima nota sulla scheda nuova e la tessera vale', function (): void {
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set(ApplicationService::PAY_ONLINE, true));
    $id = confirmedApplication($this);
    $path = applicationPaid($this, $id);
    Http::assertSent(fn (HttpRequest $r) => str_contains(urldecode($r->body()), '/quota/') && str_contains($r->body(), '2500'));

    $this->orgContext()->run($this->org->id, function () use ($id): void {
        $row = DB::table('app.online_payments')->sole();
        expect($row->status)->toBe('held')->and($row->person_id)->toBeNull()->and($row->application_id)->toBe($id)->and((int) $row->paid_cents)->toBe(2500)
            ->and(Transaction::query()->count())->toBe(0);
    });
    $this->get($path)->assertInertia(fn (Assert $page) => $page->where('paid', true));
    $this->actingAs($this->owner)->get('/gestionale/domande/'.$id)->assertInertia(fn (Assert $page) => $page->where('paid', '25,00 €'));

    $personId = $this->orgContext()->run($this->org->id, fn () => app(ApplicationService::class)->approve($id, null, 'Circolo Beta'));
    $this->orgContext()->run($this->org->id, function () use ($personId): void {
        $row = DB::table('app.online_payments')->sole();
        $tx = Transaction::query()->sole();
        expect($row->status)->toBe('settled')->and($row->person_id)->toBe($personId)->and(json_decode((string) $row->receipts, true))->toHaveCount(1)
            ->and($tx->amount_cents)->toBe(2500)->and($tx->person_id)->toBe($personId)->and($tx->method->value)->toBe('stripe')
            ->and(Category::query()->findOrFail($tx->category_id)->kind->value)->toBe('membership')
            ->and(app(MembershipService::class)->isActive($personId))->toBeTrue()
            ->and(app(OnlinePayments::class)->dues([$personId]))->toBe([]);
    });
    $accepted = receivedMail($this, $id, 'accepted');
    expect($accepted?->body)->toContain('La quota che hai pagato online è stata registrata');
});

it('respinta, il pagamento passa da controllare e si restituisce a chi ha fatto domanda, con l\'avviso per email', function (): void {
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set(ApplicationService::PAY_ONLINE, true));
    $id = confirmedApplication($this);
    applicationPaid($this, $id);

    $this->orgContext()->run($this->org->id, fn () => app(ApplicationService::class)->reject($id, 'Non è un nostro territorio', 'Circolo Beta'));
    $paymentId = $this->orgContext()->run($this->org->id, function (): string {
        $row = DB::table('app.online_payments')->sole();
        expect($row->status)->toBe('review')->and((string) $row->error)->toContain('va restituita')->and(Transaction::query()->count())->toBe(0);

        return (string) $row->id;
    });
    $rejected = receivedMail($this, $id, 'rejected');
    expect($rejected?->body)->toContain('ti sarà restituita');
    $this->actingAs($this->owner)->get('/gestionale/pagamenti-online')->assertOk()->assertInertia(fn (Assert $page) => $page->where('payments.0.person', 'Domanda di adesione')->where('payments.0.refundable', 2500));

    Mail::fake();
    Http::fake([
        'api.stripe.com/v1/checkout/sessions/*' => Http::response(['id' => 'cs_test_a', 'payment_intent' => 'pi_a']),
        'api.stripe.com/v1/refunds' => Http::response(['id' => 're_a']),
    ]);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->post("/gestionale/pagamenti-online/{$paymentId}/rimborso", ['amount' => '25,00', 'reason' => 'Domanda non accolta'])->assertSessionHas('status');
    Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/v1/refunds') && $r['payment_intent'] === 'pi_a' && (int) $r['amount'] === 2500);
    Mail::assertSent(PaymentRefunded::class, fn (PaymentRefunded $m) => $m->hasTo('mario@example.com'));
});

it('una quota pagata dopo il rifiuto non entra in prima nota: resta da controllare', function (): void {
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set(ApplicationService::PAY_ONLINE, true));
    $id = confirmedApplication($this);
    $mail = receivedMail($this, $id);
    $path = (string) parse_url((string) $mail?->actionUrl, PHP_URL_PATH);
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_b', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_b'])]);
    $this->post($path, ['provider' => 'stripe'])->assertRedirect();
    // La segreteria risponde mentre chi ha fatto domanda è ancora sulla pagina del servizio.
    $this->orgContext()->run($this->org->id, fn () => app(ApplicationService::class)->reject($id, 'Domanda doppia', 'Circolo Beta'));
    $payload = (string) json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_test_b', 'payment_status' => 'paid', 'amount_total' => 2500, 'currency' => 'eur']]]);
    $sign = ['HTTP_STRIPE_SIGNATURE' => StripeWebhook::header($payload, 'whsec_finto456', time()), 'CONTENT_TYPE' => 'application/json'];
    $this->call('POST', $this->host.'/area/webhook/stripe', [], [], [], $sign, $payload)->assertOk();
    $this->orgContext()->run($this->org->id, function (): void {
        $row = DB::table('app.online_payments')->sole();
        expect($row->status)->toBe('review')->and((string) $row->error)->toContain('va restituita')->and(Transaction::query()->count())->toBe(0);
    });
});

it('la pagina di pagamento della quota non si apre per una domanda già decisa e l\'importo sbagliato resta da controllare', function (): void {
    $this->orgContext()->run($this->org->id, fn () => app(OrgSettings::class)->set(ApplicationService::PAY_ONLINE, true));
    $id = confirmedApplication($this);
    $mail = receivedMail($this, $id);
    $path = (string) parse_url((string) $mail?->actionUrl, PHP_URL_PATH);
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_c', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_c'])]);
    $this->post($path, ['provider' => 'stripe'])->assertRedirect();
    $payload = (string) json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_test_c', 'payment_status' => 'paid', 'amount_total' => 1000, 'currency' => 'eur']]]);
    $sign = ['HTTP_STRIPE_SIGNATURE' => StripeWebhook::header($payload, 'whsec_finto456', time()), 'CONTENT_TYPE' => 'application/json'];
    $this->call('POST', $this->host.'/area/webhook/stripe', [], [], [], $sign, $payload)->assertOk();
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.online_payments')->sole()->status)->toBe('review'));

    $this->orgContext()->run($this->org->id, fn () => app(ApplicationService::class)->reject($id, 'Domanda doppia', 'Circolo Beta'));
    $this->get($path)->assertNotFound();
});
