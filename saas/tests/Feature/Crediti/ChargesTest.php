<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Http\Middleware\AuthenticateMember;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Services\ChargeService;
use App\Modules\Crediti\Services\CreditService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Addebito dal vivo con il QR (AssoCrediti, passo D4, dal plugin Credits::create_charge / pay_charge). Dati inventati.

beforeEach(function (): void {
    config(['saas.credits.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Epsilon');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    [$this->anna, $this->party] = $this->orgContext()->run($this->org->id, function (): array {
        app(OrgSettings::class)->set('ente.email', 'segreteria@epsilon.example');
        app(OrgSettings::class)->set('ente.phone', '06 1234567');
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, Account::query()->sole()->id, 3000);
        app(CreditService::class)->adjust($anna->id, 10, 'Regalo', null);
        $party = app(ActivityService::class)->save(null, ['name' => 'Serata', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 1000, 'weekdays' => [1], 'credit_price' => 3]);

        return [$anna, $party];
    });
});

it('lo staff crea l\'addebito, il socio paga una sola volta e il saldo scende', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(ChargeService::class);
        $c = $svc->create(0, '', $this->party->id, (string) Str::uuid());
        expect($c['credits'])->toBe(3)->and($c['label'])->toBe('Serata')->and(ChargeService::state($c))->toBe('ok')
            ->and($svc->qrUrl($c['code']))->toEndWith('/area/crediti/qr/'.$c['code']);

        expect($svc->payAsMember($c['code'], $this->anna->id))->toBe('Pagamento di 3 AssoCrediti riuscito.')
            ->and(app(CreditService::class)->balance($this->anna->id))->toBe(7)
            ->and($svc->forMember($c['code'], $this->anna->id)['paid_by_me'])->toBeTrue()
            ->and(fn () => $svc->pay($c['code'], $this->anna->id))->toThrow(CreditError::class, 'Questo addebito è già stato pagato.')
            ->and(app(CreditService::class)->balance($this->anna->id))->toBe(7);
    });
});

it('controlli: importo, testo, attività senza prezzo, saldo insufficiente, scaduto, annullato', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(ChargeService::class);
        expect(fn () => $svc->create(0, 'Bar', null, (string) Str::uuid()))->toThrow(CreditError::class, 'Indica la quantità da addebitare.')
            ->and(fn () => $svc->create(2, ' ', null, (string) Str::uuid()))->toThrow(CreditError::class, 'Scrivi per cosa è l\'addebito.')
            ->and(fn () => $svc->create(2, 'Bar', (string) Str::uuid(), (string) Str::uuid()))->toThrow(CreditError::class, 'Questa attività non prevede il pagamento in AssoCrediti.');

        $big = $svc->create(50, 'Cena', null, (string) Str::uuid());
        expect(fn () => $svc->pay($big['code'], $this->anna->id))->toThrow(CreditError::class, 'Saldo insufficiente');

        $old = $svc->create(1, 'Caffè', null, (string) Str::uuid());
        $this->travel(6)->minutes();
        expect(fn () => $svc->pay($old['code'], $this->anna->id))->toThrow(CreditError::class, 'Questo QR è scaduto');

        $gone = $svc->create(1, 'Acqua', null, (string) Str::uuid());
        $svc->cancel($gone['id']);
        expect(fn () => $svc->pay($gone['code'], $this->anna->id))->toThrow(CreditError::class, 'Questo addebito è stato annullato.')
            ->and(fn () => $svc->cancel($gone['id']))->toThrow(CreditError::class, 'L\'addebito è già stato pagato o annullato.')
            ->and(app(CreditService::class)->balance($this->anna->id))->toBe(10);
    });
});

it('la pagina dello staff mostra il QR e lo stato', function (): void {
    $this->actingAs($this->owner)->post('/gestionale/crediti/incasso', ['credits' => 2, 'label' => 'Ingresso'])->assertRedirectContains('/gestionale/crediti/incasso?addebito=');
    $id = $this->orgContext()->run($this->org->id, fn (): string => (string) DB::table('app.credit_charges')->value('id'));
    $this->actingAs($this->owner)->get('/gestionale/crediti/incasso?addebito='.$id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Crediti/Incasso')->where('charge.amount', '2 AssoCrediti')->where('charge.state', 'ok'));
    $this->actingAs($this->owner)->getJson('/gestionale/crediti/incasso/'.$id.'/stato')->assertOk()->assertJson(['state' => 'ok']);
});

/** Il link d'accesso dell'area soci creato dalla segreteria (come in OnlinePaymentsTest), relativo al dominio dell'associazione. */
function chargeLoginPath(object $test, string $personId): string
{
    $link = (string) $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$personId}/area-soci/link")->json('link');

    return substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));
}

it('aprire il link del QR non paga: si paga solo con «Conferma e paga» (POST nel gruppo web, con CSRF)', function (): void {
    $host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $code = $this->orgContext()->run($this->org->id, fn (): string => app(ChargeService::class)->create(2, 'Ingresso', null, (string) Str::uuid())['code']);
    $cookie = (string) $this->post($host.chargeLoginPath($this, $this->anna->id))->getCookie('as_socio', false)?->getValue();
    $member = fn () => $this->withUnencryptedCookie('as_socio', $cookie);

    $member()->get($host.'/area/crediti/qr/'.$code)->assertOk()->assertInertia(fn (Assert $page) => $page->component('AreaSoci/PagaQr')->where('charge.state', 'ok'));
    $member()->get($host.'/area/crediti/qr/'.$code)->assertOk();
    $this->orgContext()->run($this->org->id, fn () => expect(app(CreditService::class)->balance($this->anna->id))->toBe(10));

    $member()->post($host.'/area/crediti/qr/'.$code)->assertSessionHas('status', 'Pagamento di 2 AssoCrediti riuscito.');
    $member()->post($host.'/area/crediti/qr/'.$code)->assertSessionHasErrors(['charge' => 'Questo addebito è già stato pagato.']);
    $this->orgContext()->run($this->org->id, fn () => expect(app(CreditService::class)->balance($this->anna->id))->toBe(8));

    expect(Route::getRoutes()->getByName('member.charge.pay')?->methods())->toBe(['POST'])
        ->and(Route::getRoutes()->getByName('member.charge.pay')?->gatherMiddleware())->toContain('web')
        // Il controllo CSRF del gruppo web (ValidateCsrfToken o, dalle versioni nuove di Laravel, PreventRequestForgery).
        ->and(collect(app(Kernel::class)->getMiddlewareGroups()['web'])->contains(static fn (string $m): bool => str_contains($m, 'Csrf') || str_contains($m, 'RequestForgery')))->toBeTrue();
});

it('senza accesso il QR porta al login e poi torna lì, solo per la stessa associazione; l\'uscita lo dimentica', function (): void {
    $host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $qr = '/area/crediti/qr/'.str_repeat('ab', 12);
    $this->get($host.$qr)->assertRedirect('/area/accesso')->assertSessionHas(AuthenticateMember::RETURN);

    // Stesso indirizzo salvato da un'altra associazione: dopo l'accesso si va all'area soci.
    $this->withSession([AuthenticateMember::RETURN => ['path' => $qr, 'org' => (string) Str::uuid()]])
        ->post($host.chargeLoginPath($this, $this->anna->id))->assertRedirect('/area');
    // Un indirizzo che non è di un QR non si segue mai.
    $this->withSession([AuthenticateMember::RETURN => ['path' => '//altro.example/x', 'org' => $this->org->id]])
        ->post($host.chargeLoginPath($this, $this->anna->id))->assertRedirect('/area');
    // Della stessa associazione: si torna al QR, una volta sola.
    $this->withSession([AuthenticateMember::RETURN => ['path' => $qr, 'org' => $this->org->id]])
        ->post($host.chargeLoginPath($this, $this->anna->id))->assertRedirect($qr)->assertSessionMissing(AuthenticateMember::RETURN);
});
