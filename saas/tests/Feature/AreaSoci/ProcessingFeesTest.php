<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\AreaSoci\Payments\StripeWebhook;
use App\Modules\AreaSoci\Services\ProcessingFees;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// Dati di prova inventati; Stripe è simulato.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-15 10:00:00'));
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
    [$this->anna, $this->cash] = $this->orgContext()->run($this->org->id, function (): array {
        app(OrgSettings::class)->set(MembershipService::DEFAULT_FEE, 2500);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 3000, 'weekdays' => [1, 2, 3, 4, 5, 6, 7]]);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, now()->format('Y-m'));

        return [$anna, Account::query()->sole()->id];
    });
    Http::preventStrayRequests();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->put('/gestionale/pagamenti-online', [
        'stripe_enabled' => true, 'stripe_secret' => 'sk_test_finta123', 'stripe_webhook' => 'whsec_finto456', 'account_id' => $this->cash,
    ])->assertSessionHas('status');
    $link = (string) $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$this->anna->id}/area-soci/link")->json('link');
    $this->cookie = (string) $this->post($this->host.substr($link, strlen(StaffLinkController::baseUrl($this->org->slug))))->getCookie('as_socio', false)?->getValue();
});

function feeKeys(object $test): array
{
    $keys = [];
    $test->withUnencryptedCookie('as_socio', $test->cookie)->get($test->host.'/area/paga')->assertInertia(function (Assert $page) use (&$keys) {
        $keys = array_column($page->toArray()['props']['dues'], 'key');
    });

    return $keys;
}

function feeStripe(object $test, int $total): void
{
    $payload = (string) json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_test_f', 'payment_status' => 'paid', 'amount_total' => $total, 'currency' => 'eur']]]);
    $sign = ['HTTP_STRIPE_SIGNATURE' => StripeWebhook::header($payload, 'whsec_finto456', time()), 'CONTENT_TYPE' => 'application/json'];
    $test->call('POST', $test->host.'/area/webhook/stripe', [], [], [], $sign, $payload)->assertOk();
}

it('calcola il supplemento sul totale addebitato', function (): void {
    // 55,00 € dovuti, 0,25 € + 1,5 %: (5500 + 25) / 0,985 = 5609,14 → 5610, quindi 110 centesimi in più
    expect(ProcessingFees::surcharge(5500, 25, 150))->toBe(110)
        ->and(ProcessingFees::surcharge(0, 25, 150))->toBe(0)
        ->and(ProcessingFees::surcharge(1000, 0, 0))->toBe(0)
        ->and(ProcessingFees::surcharge(1000, 20, 0))->toBe(20);
});

it('di partenza è spenta: nessuna commissione, nessuna frase', function (): void {
    $keys = feeKeys($this);
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::sequence()
        ->push(['id' => 'cs_test_f', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_f'])
        ->push(['id' => 'cs_test_g', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_g'])]);
    $this->withUnencryptedCookie('as_socio', $this->cookie)->get($this->host.'/area/paga')->assertInertia(fn (Assert $page) => $page->where('feeNotes', []));
    $this->withUnencryptedCookie('as_socio', $this->cookie)->post($this->host.'/area/paga', ['keys' => $keys, 'provider' => 'stripe'])->assertRedirect();
    $this->orgContext()->run($this->org->id, function (): void {
        $p = app(OnlinePayments::class)->list(null)[0];
        expect($p['amount_cents'])->toBe(5500)->and($p['items'])->toHaveCount(2);
    });
});

it('accesa su un metodo aggiunge la voce, la mostra sotto il pulsante e la registra a parte senza ricevuta', function (): void {
    $this->actingAs($this->owner)->put('/gestionale/pagamenti-online/commissioni', ['stripe_fixed' => '0,25', 'stripe_pct' => '1,5', 'stripe_pass' => true])->assertSessionHasNoErrors();
    $keys = feeKeys($this);
    $member = fn () => $this->withUnencryptedCookie('as_socio', $this->cookie);
    $member()->get($this->host.'/area/paga')->assertInertia(fn (Assert $page) => $page->where('feeNotes.stripe', 'Con questo metodo si aggiunge una commissione di incasso (1,5% + 0,25 €) al totale.'));
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_f', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_f'])]);
    $member()->post($this->host.'/area/paga', ['keys' => $keys, 'provider' => 'stripe'])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_f');
    Http::assertSent(fn (Illuminate\Http\Client\Request $r) => str_contains($r->body(), 'Commissione'));

    $this->orgContext()->run($this->org->id, function (): void {
        $p = app(OnlinePayments::class)->list(null)[0];
        expect($p['amount_cents'])->toBe(5610)->and($p['items'])->toHaveCount(3)->and($p['items'][2]['key'])->toStartWith('f:')->and($p['items'][2]['amount_cents'])->toBe(110);
    });

    feeStripe($this, 5610);
    $this->orgContext()->run($this->org->id, function (): void {
        $p = app(OnlinePayments::class)->list(null)[0];
        $fee = Transaction::query()->where('amount_cents', 110)->sole();
        expect($p['status'])->toBe('settled')->and($p['receipts'])->toHaveCount(2)
            ->and(Category::query()->findOrFail($fee->category_id)->kind->value)->toBe('other_income')
            ->and($fee->description)->toContain('Commissione di incasso')
            ->and(DB::table('app.receipts')->count())->toBe(2)
            ->and((int) Transaction::query()->sum('amount_cents'))->toBe(5610);
    });
});

it('mai sulla donazione: solo donazione senza commissione, in mezzo ad altre voci la commissione è sul resto', function (): void {
    $this->actingAs($this->owner)->put('/gestionale/pagamenti-online/commissioni', ['stripe_fixed' => '0,25', 'stripe_pct' => '1,5', 'stripe_pass' => true])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->put('/gestionale/pagamenti-online/donazioni', ['checkout' => true, 'amount' => '5'])->assertSessionHasNoErrors();
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::sequence()
        ->push(['id' => 'cs_test_f', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_f'])
        ->push(['id' => 'cs_test_g', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_g'])]);
    $member = fn () => $this->withUnencryptedCookie('as_socio', $this->cookie);
    $member()->post($this->host.'/area/paga', ['keys' => [], 'donation_cents' => 1000, 'provider' => 'stripe'])->assertRedirect();
    $this->orgContext()->run($this->org->id, function (): void {
        $p = app(OnlinePayments::class)->list(null)[0];
        expect($p['amount_cents'])->toBe(1000)->and($p['items'])->toHaveCount(1);
    });
    $member()->post($this->host.'/area/paga', ['keys' => feeKeys($this), 'donation_cents' => 1000, 'provider' => 'stripe'])->assertRedirect();
    $this->orgContext()->run($this->org->id, function (): void {
        $paid = array_values(array_filter(app(OnlinePayments::class)->list(null), static fn (array $p): bool => $p['amount_cents'] > 1000));
        expect($paid[0]['amount_cents'])->toBe(5500 + 110 + 1000);
    });
});

it('le commissioni le imposta solo chi ha le impostazioni, con valori sensati', function (): void {
    $this->actingAs($this->owner)->put('/gestionale/pagamenti-online/commissioni', ['stripe_pct' => '30'])->assertSessionHasErrors('stripe_pct');
    $this->actingAs($this->owner)->put('/gestionale/pagamenti-online/commissioni', ['paypal_fixed' => '50'])->assertSessionHasErrors('paypal_fixed');
    $this->actingAs($this->owner)->put('/gestionale/pagamenti-online/commissioni', ['sumup_pct' => 'abc'])->assertSessionHasErrors('sumup_pct');
    $this->actingAs($this->owner)->get('/gestionale/pagamenti-online/commissioni')->assertOk()->assertInertia(fn (Assert $page) => $page->component('AreaSoci/Commissioni')
        ->has('methods', 4)->where('methods.0.pass', false));

    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $this->actingAs($op)->put('/gestionale/pagamenti-online/commissioni', ['stripe_pass' => true])->assertForbidden();
    $this->orgContext()->run($this->org->id, fn () => expect(app(ProcessingFees::class)->passes('stripe'))->toBeFalse());
});
