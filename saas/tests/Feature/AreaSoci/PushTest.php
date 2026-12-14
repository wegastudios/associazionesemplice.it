<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Models\PushKeys;
use App\Modules\AreaSoci\Models\PushSubscription;
use App\Modules\AreaSoci\Push\MemberPush;
use App\Modules\AreaSoci\Push\WebPushCrypto;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Models\Person;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// Notifiche push dell'area soci: spente di default, chiavi cifrate, dispositivi per socio. Servizio di push simulato (nessuna rete). Dati inventati.

beforeEach(function (): void {
    config(['saas.member_app.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'member_app' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Zeta');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $this->anna = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']));
});

function pshFake(array $stubs): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake($stubs);
}

function pshCookie(object $test): string
{
    $link = (string) $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$test->anna->id}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));

    return (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
}

function pshTurnOn(object $test): void
{
    $test->actingAs($test->owner)->put('/gestionale/area-soci/app', ['enabled' => true, 'push' => true])->assertSessionHas('status');
}

/** @return array{endpoint: string, p256dh: string, auth: string} un dispositivo finto con chiavi vere */
function pshDevice(string $name = 'a'): array
{
    $k = WebPushCrypto::newKeypair();

    return ['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.$name, 'p256dh' => WebPushCrypto::b64u($k['public']), 'auth' => WebPushCrypto::b64u(random_bytes(16))];
}

it('è spenta di default: nessuna chiave, nessun dispositivo, le rotte non esistono', function (): void {
    $cookie = pshCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $page) => $page->where('member.push', null));
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', pshDevice())->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche/prova')->assertNotFound();
    // L'app accesa ma le notifiche no: restano spente.
    $this->actingAs($this->owner)->put('/gestionale/area-soci/app', ['enabled' => true, 'push' => false])->assertSessionHas('status');
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $page) => $page->where('member.push', null));
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.push_keys')->count())->toBe(0));
    // Le notifiche non vanno accese senza l'app.
    $this->actingAs($this->owner)->put('/gestionale/area-soci/app', ['enabled' => false, 'push' => true])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(app(MemberPush::class)->enabled())->toBeFalse());
});

it('accese: chiave pubblica al browser, privata cifrata e mai in chiaro nel database', function (): void {
    pshTurnOn($this);
    $cookie = pshCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('member.push.devices', 0)->has('member.push.key'));
    $key = $this->orgContext()->run($this->org->id, fn () => (string) DB::table('app.push_keys')->value('public_key'));
    expect(strlen(WebPushCrypto::unb64u($key)))->toBe(65);

    $this->orgContext()->run($this->org->id, function () use ($key): void {
        $raw = (string) DB::selectOne("SELECT encode(private_key_enc, 'hex') AS h FROM app.push_keys")->h;
        expect(DB::table('app.push_keys')->count())->toBe(1)->and((string) DB::table('app.push_keys')->value('public_key'))->toBe($key)->and($raw)->not->toContain(bin2hex('PRIVATE KEY'))->and($raw)->not->toContain(bin2hex(base64_encode('PRIVATE KEY')));
        // Alla seconda visita la chiave è la stessa.
        expect(app(MemberPush::class)->publicKey())->toBe($key);
    });
});

it('il socio attiva e toglie i dispositivi: indirizzo e chiavi cifrati, uno stesso dispositivo non si raddoppia, massimo dieci', function (): void {
    pshTurnOn($this);
    $cookie = pshCookie($this);
    $a = pshDevice('aaa');
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', $a)->assertSessionHas('status');
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', $a)->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, function () use ($a): void {
        $raw = (string) DB::selectOne("SELECT encode(sub_enc, 'hex') AS h FROM app.push_subscriptions")->h;
        expect(PushSubscription::query()->count())->toBe(1)->and($raw)->not->toContain(bin2hex('fcm.googleapis.com'))->and($raw)->not->toContain(bin2hex($a['auth']))
            ->and(PushSubscription::query()->sole()->sub)->toBe($a);
    });

    // Indirizzi non riconosciuti e chiavi sbagliate si rifiutano.
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', ['endpoint' => 'https://evil.example.com/x'] + $a)->assertSessionHasErrors('push');
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', ['p256dh' => 'AAAA'] + $a)->assertSessionHasErrors('push');

    $this->orgContext()->run($this->org->id, function (): void {
        for ($i = 1; $i < 10; $i++) {
            app(MemberPush::class)->subscribe($this->anna->id, pshDevice('d'.$i));
        }
    });
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', pshDevice('undicesimo'))->assertSessionHasErrors('push');
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(10));

    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche/togli', ['endpoint' => $a['endpoint']])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(9));
});

it('invia con cifratura e firma VAPID, toglie i dispositivi che non esistono più e dopo cinque errori', function (): void {
    pshTurnOn($this);
    $cookie = pshCookie($this);
    $ok = pshDevice('ok');
    $gone = pshDevice('gone');
    $bad = pshDevice('bad');
    foreach ([$ok, $gone, $bad] as $d) {
        $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', $d)->assertSessionHas('status');
    }
    pshFake(['https://fcm.googleapis.com/fcm/send/ok' => Http::response('', 201), 'https://fcm.googleapis.com/fcm/send/gone' => Http::response('', 410), 'https://fcm.googleapis.com/fcm/send/bad' => Http::response('', 500)]);

    $sent = $this->orgContext()->run($this->org->id, fn () => app(MemberPush::class)->notify([$this->anna->id], 'Circolo Zeta', '<b>Nuovo</b> evento sabato', '/area/eventi'));
    expect($sent)->toBe(1);
    $request = null;
    foreach (Http::recorded() as [$r]) {
        if (str_ends_with($r->url(), '/ok')) {
            $request = $r;
        }
    }
    expect($request->header('Content-Encoding')[0])->toBe('aes128gcm')->and($request->header('Authorization')[0])->toStartWith('vapid t=')->toContain(', k=')
        ->and(strlen($request->body()))->toBeGreaterThan(86);
    $this->orgContext()->run($this->org->id, function () use ($gone, $bad): void {
        $left = PushSubscription::query()->get();
        expect($left->count())->toBe(2)->and($left->pluck('endpoint_hash')->all())->not->toContain(hash('sha256', $gone['endpoint']))
            ->and($left->firstWhere('endpoint_hash', hash('sha256', $bad['endpoint']))->failures)->toBe(1);
    });
    for ($i = 0; $i < 4; $i++) {
        $this->orgContext()->run($this->org->id, fn () => app(MemberPush::class)->notify([$this->anna->id], 'Circolo Zeta', 'Ancora'));
    }
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(1));
});

it('la prova arriva a chi è entrato e un invio senza dispositivi non fa nulla', function (): void {
    pshTurnOn($this);
    $cookie = pshCookie($this);
    pshFake(['https://fcm.googleapis.com/fcm/send/prova' => Http::response('', 201)]);
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche/prova')->assertSessionHasErrors('push');
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', pshDevice('prova'))->assertSessionHas('status');
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche/prova')->assertSessionHas('status');
    expect(Http::recorded())->toHaveCount(1);
});

it('rifare le chiavi chiede la password e toglie i dispositivi; eliminare la persona toglie i suoi', function (): void {
    pshTurnOn($this);
    $cookie = pshCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', pshDevice('x'))->assertSessionHas('status');
    $before = $this->orgContext()->run($this->org->id, fn () => (string) DB::table('app.push_keys')->value('public_key'));

    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $this->actingAs($op)->withSession(['auth.password_confirmed_at' => time()])->delete('/gestionale/area-soci/app/chiavi')->assertForbidden();
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0])->delete('/gestionale/area-soci/app/chiavi');
    $this->orgContext()->run($this->org->id, fn () => expect((string) DB::table('app.push_keys')->value('public_key'))->toBe($before)->and(PushSubscription::query()->count())->toBe(1));

    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->delete('/gestionale/area-soci/app/chiavi')->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.push_keys')->count())->toBe(0)->and(PushSubscription::query()->count())->toBe(0));

    $this->orgContext()->run($this->org->id, function (): void {
        app(MemberPush::class)->subscribe($this->anna->id, pshDevice('y'));
        expect(PushSubscription::query()->count())->toBe(1);
        event(new PersonDeleted($this->anna->id, 'Anna Verdi'));
        expect(PushSubscription::query()->count())->toBe(0);
    });
});

it('quando il socio esce le notifiche si spengono: da un dispositivo solo il suo, da tutti o dalla segreteria tutti', function (): void {
    pshTurnOn($this);
    $one = pshCookie($this);
    $two = pshCookie($this);
    $a = pshDevice('uno');
    $b = pshDevice('due');
    $this->withUnencryptedCookie('as_socio', $one)->post($this->host.'/area/notifiche', $a)->assertSessionHas('status');
    $this->withUnencryptedCookie('as_socio', $two)->post($this->host.'/area/notifiche', $b)->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(2));

    // Esce dal primo dispositivo: resta solo il secondo.
    $this->withUnencryptedCookie('as_socio', $one)->post($this->host.'/area/esci');
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->pluck('endpoint_hash')->all())->toBe([hash('sha256', $b['endpoint'])]));

    // Esce da tutti i dispositivi (anche quelli senza sessione conosciuta).
    $this->orgContext()->run($this->org->id, fn () => app(MemberPush::class)->subscribe($this->anna->id, pshDevice('vecchio')));
    $this->withUnencryptedCookie('as_socio', $two)->post($this->host.'/area/esci-ovunque');
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(0));

    // La segreteria lo fa uscire.
    $three = pshCookie($this);
    $this->withUnencryptedCookie('as_socio', $three)->post($this->host.'/area/notifiche', pshDevice('tre'))->assertSessionHas('status');
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$this->anna->id}/area-soci/esci")->assertOk();
    $this->orgContext()->run($this->org->id, fn () => expect(PushSubscription::query()->count())->toBe(0));
});

it('un dispositivo che non risponde conta come errore e dopo cinque volte si toglie', function (): void {
    pshTurnOn($this);
    $cookie = pshCookie($this);
    $slow = pshDevice('slow');
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', $slow)->assertSessionHas('status');
    pshFake(['https://fcm.googleapis.com/fcm/send/slow' => static fn () => throw new ConnectionException('timeout')]);

    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(MemberPush::class)->notify([$this->anna->id], 'Circolo Zeta', 'Prova'))->toBe(0)
            ->and(PushSubscription::query()->sole()->failures)->toBe(1);
        for ($i = 0; $i < MemberPush::MAX_FAILURES - 1; $i++) {
            app(MemberPush::class)->notify([$this->anna->id], 'Circolo Zeta', 'Ancora');
        }
        expect(PushSubscription::query()->count())->toBe(0);
    });
});

it('le chiavi VAPID si creano una volta sola, anche con una riga già scritta da un\'altra richiesta', function (): void {
    pshTurnOn($this);
    $this->orgContext()->run($this->org->id, function (): void {
        $push = app(MemberPush::class);
        $first = $push->vapid();
        expect($push->vapid()['public'])->toBe($first['public'])->and(PushKeys::query()->count())->toBe(1);
        // La corsa: un'altra richiesta ha già scritto la riga (UNIQUE su org_id), la nostra scrittura va in conflitto senza rompere nulla.
        $k = WebPushCrypto::newKeypair();
        expect(fn () => PushKeys::query()->getConnection()->transaction(static fn () => PushKeys::query()->create(['public_key' => WebPushCrypto::b64u($k['public']), 'private_key' => $k['pem']])))
            ->toThrow(UniqueConstraintViolationException::class)
            ->and(PushKeys::query()->count())->toBe(1);
    });
});

it('il tocco sulla notifica porta solo dentro l\'area soci', function (): void {
    $areaPath = new ReflectionMethod(MemberPush::class, 'areaPath');
    foreach (['/area', '/area/eventi', '/area/eventi?x=1'] as $ok) {
        expect($areaPath->invoke(null, $ok))->toBe($ok);
    }
    foreach (['', '/areaxyz', '/area/../gestionale', '//evil.example/area', '/area//evil', 'https://evil.example/area', '/area\x', "/area/a\nb", '/gestionale'] as $bad) {
        expect($areaPath->invoke(null, $bad))->toBe('/area');
    }
});

it('la notifica per un minore arriva al genitore che usa l\'area soci, e un promemoria della tessera parte anche sul telefono', function (): void {
    pshTurnOn($this);
    $cookie = pshCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->post($this->host.'/area/notifiche', pshDevice('mamma'))->assertSessionHas('status');
    pshFake(['https://fcm.googleapis.com/fcm/send/mamma' => Http::response('', 201)]);

    $sent = $this->orgContext()->run($this->org->id, function (): int {
        $child = Person::create(['first_name' => 'Luca', 'last_name' => 'Verdi', 'birth_date' => '2018-01-01']);
        DB::table('app.guardians')->insert(['org_id' => $this->org->id, 'person_id' => $child->id, 'guardian_person_id' => $this->anna->id, 'is_operative' => true]);

        return app(MemberPush::class)->notify([$child->id], 'Circolo Zeta', 'La tessera sta per scadere');
    });
    expect($sent)->toBe(1);
});
