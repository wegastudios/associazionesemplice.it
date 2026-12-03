<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Contracts\MemberNotifications;
use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Models\PushKeys;
use App\Modules\AreaSoci\Models\PushSubscription;
use App\Modules\AreaSoci\Models\WalletSettings;
use App\Modules\AreaSoci\Push\MemberPush;
use App\Modules\AreaSoci\Push\WebPushCrypto;
use App\Modules\AreaSoci\Services\MemberAppAddOnData;
use App\Modules\AreaSoci\Wallet\MemberWallet;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MenuLink;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\PersonDeletion;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Add-on «App dei soci» (member_app): PWA e notifiche push esistono solo con l'add-on; senza, dispositivi e chiavi si cancellano. Dati inventati.

/** @param  array<string, mixed>  $packages */
function mapRights(array $packages, int $rev = 1): void
{
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($packages, $rev) implements Entitlements
    {
        /** @param  array<string, mixed>  $packages */
        public function __construct(private array $packages, private int $rev) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements($this->rev, 'active', null, null, 150, 3, 5, $this->packages, null, null, 'media');
        }
    });
}

/** @return array{endpoint: string, p256dh: string, auth: string} */
function mapDevice(string $name = 'a'): array
{
    $k = WebPushCrypto::newKeypair();

    return ['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.$name, 'p256dh' => WebPushCrypto::b64u($k['public']), 'auth' => WebPushCrypto::b64u(random_bytes(16))];
}

beforeEach(function (): void {
    if (! WebPushCrypto::supported()) {
        $this->markTestSkipped('openssl non disponibile');
    }
    config(['saas.member_app.enabled' => true]);
    mapRights(['member_area' => [], 'member_app' => []]);
    $this->org = $this->createOrg('Circolo Omega');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $this->anna = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']));
});

function mapCookie(object $test): string
{
    $link = (string) $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$test->anna->id}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));

    return (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
}

/** App e notifiche accese, un dispositivo iscritto, chiavi create. */
function mapTurnOn(object $test): void
{
    $test->actingAs($test->owner)->put('/gestionale/area-soci/app', ['enabled' => true, 'push' => true])->assertSessionHas('status');
    app(OrgContext::class)->run($test->org->id, function () use ($test): void {
        app(MemberPush::class)->vapid(); // crea le chiavi, come alla prima visita dell'area soci
        app(MemberPush::class)->subscribe($test->anna->id, mapDevice('uno'));
        expect(PushSubscription::query()->count())->toBe(1)->and(PushKeys::query()->count())->toBe(1);
    });
}

it('con l\'add-on la pagina del gestionale esiste e la voce di menu c\'è', function (): void {
    $this->actingAs($this->owner)->get('/gestionale/area-soci/app')->assertOk()->assertInertia(fn (Assert $p) => $p->component('AreaSoci/AppDeiSoci')->where('app.enabled', false)->where('app.push', false));
    $links = mapLinks();
    expect($links)->toHaveCount(1)->and($links[0]->href)->toBe('/gestionale/area-soci/app');
});

it('senza l\'add-on tutto risponde 404, anche se l\'impostazione era accesa: il service worker si toglie da solo', function (): void {
    mapTurnOn($this);
    $cookie = mapCookie($this);
    $this->get($this->host.'/area/app.webmanifest')->assertOk();

    // Senza abbonamento letto dal portale (rev 0) decide l'interruttore di rilascio: spento, l'add-on non c'è (i diritti finti non reggono tra due richieste).
    config(['saas.member_app.enabled' => false]);
    $this->get($this->host.'/area/app.webmanifest')->assertNotFound();
    $this->get($this->host.'/area/offline')->assertNotFound();
    expect($this->get($this->host.'/area/sw.js')->assertOk()->getContent())->toContain('unregister')->not->toContain('caches.add');
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('member.pwa', null)->where('member.push', null));
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', mapDevice('due'))->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche/prova')->assertNotFound();
    $this->actingAs($this->owner)->get('/gestionale/area-soci/app')->assertNotFound();
    $this->actingAs($this->owner)->put('/gestionale/area-soci/app', ['enabled' => true])->assertNotFound();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->delete('/gestionale/area-soci/app/chiavi')->assertNotFound();
    // Il modulo di pagamenti online non porta più la scheda dell'app.
    $this->actingAs($this->owner)->get('/gestionale/pagamenti-online')->assertInertia(fn (Assert $p) => $p->missing('app'));
});

it('il passaggio notturno cancella dispositivi e chiavi a chi ha perso l\'add-on e non tocca gli altri', function (): void {
    mapTurnOn($this);
    $this->artisan('saas:member-app:revoke')->assertSuccessful(); // con l'add-on
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(1)->and(PushKeys::query()->count())->toBe(1));

    mapRights(['member_area' => []], 0); // senza abbonamento (prova, demo): non si tocca
    $this->artisan('saas:member-app:revoke')->assertSuccessful();
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(1));

    mapRights(['member_area' => []]); // abbonamento senza il pacchetto
    $this->artisan('saas:member-app:revoke')->assertSuccessful();
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(0)->and(PushKeys::query()->count())->toBe(0));
});

it('i dati dell\'add-on: contati, registrati e cancellabili con purge()', function (): void {
    mapTurnOn($this);
    $this->orgContext()->run($this->org->id, function (): void {
        $data = app(MemberAppAddOnData::class);
        expect($data->feature())->toBe(Feature::MemberApp)->and($data->count())->toBe(2)
            ->and(array_map(static fn (object $o): string => $o::class, iterator_to_array(app()->tagged(AddOnData::TAG), false)))->toContain(MemberAppAddOnData::class)
            ->and($data->purge())->toBe(2)->and($data->count())->toBe(0)->and($data->purge())->toBe(0);
    });
});

it('anonimizzare la persona cancella i suoi dispositivi, anche nel passaggio notturno', function (): void {
    mapTurnOn($this);
    $this->orgContext()->run($this->org->id, function (): void {
        app(PersonDeletion::class)->delete($this->anna->id);
        expect(PushSubscription::query()->count())->toBe(0);
    });

    // Già eliminata ma non ancora anonima (rete di sicurezza notturna).
    $bruno = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com']));
    $this->orgContext()->run($this->org->id, function () use ($bruno): void {
        app(MemberPush::class)->subscribe($bruno->id, mapDevice('tre'));
        Person::query()->findOrFail($bruno->id)->delete();
        expect(PushSubscription::query()->count())->toBe(1)->and(app(PersonDeletion::class)->anonymizeDeleted())->toBe(1)->and(PushSubscription::query()->count())->toBe(0);
    });
});

it('il contratto MemberNotifications è quello di MemberPush e senza add-on non manda nulla', function (): void {
    mapTurnOn($this);
    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(MemberNotifications::class))->toBeInstanceOf(MemberPush::class);
    });
    config(['saas.member_app.enabled' => false]);
    $this->orgContext()->run($this->org->id, fn () => expect(app(MemberNotifications::class)->notify([$this->anna->id], 'Titolo', 'Testo', '/area'))->toBe(0));
});

/** @return list<MenuLink> le voci di menu dell'add-on App dei soci */
function mapLinks(): array
{
    $out = [];
    foreach (app()->tagged(MenuSection::TAG) as $section) {
        if (! $section instanceof MenuSection) {
            continue;
        }
        foreach ($section->links() as $link) {
            if ($link->feature === Feature::MemberApp) {
                $out[] = $link;
            }
        }
    }

    return $out;
}

it('togliendo l\'add-on si cancellano anche certificati e chiavi del Wallet e la funzione si spegne', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        WalletSettings::query()->create(['google_issuer' => '3388000000012345678', 'google_email' => 'wallet@progetto.iam.gserviceaccount.com', 'google_key' => 'chiave-finta']);
        app(OrgSettings::class)->set(MemberWallet::ENABLED, true);
        $data = app(MemberAppAddOnData::class);
        expect($data->count())->toBe(1)->and(DB::selectOne("SELECT encode(google_key_enc, 'hex') AS h FROM app.wallet_settings")->h)->not->toContain(bin2hex('chiave-finta'));

        expect($data->revokeNow())->toBe(1)->and(WalletSettings::query()->count())->toBe(0)->and(app(OrgSettings::class)->get(MemberWallet::ENABLED, false))->toBeFalse()
            ->and($data->count())->toBe(0)->and($data->revokeNow())->toBe(0);
    });
});
