<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Wallet\GoogleWallet;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Tessera nel telefono (Apple Wallet e Google Wallet): spenta di default, chiavi cifrate, file firmati. Certificati finti creati qui. Dati inventati.

beforeEach(function (): void {
    if (! class_exists(ZipArchive::class) || ! function_exists('openssl_pkcs7_sign')) {
        $this->markTestSkipped('zip o openssl non disponibili');
    }
    config(['saas.member_app.enabled' => true]); // la tessera nel telefono sta nell'add-on App dei soci
    $this->travelTo(new DateTimeImmutable('2026-11-15 10:00:00'));
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'member_app' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Wallet');
    $this->host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
    $this->anna = $this->orgContext()->run($this->org->id, function (): Person {
        $p = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com', 'card_number' => '12']);
        app(MembershipService::class)->renewWithPayment($p->id, Account::query()->sole()->id, 3000);

        return $p;
    });
});

function wltCookie(object $test): string
{
    $link = (string) $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()])->postJson("/gestionale/soci/{$test->anna->id}/area-soci/link")->json('link');
    $path = substr($link, strlen(StaffLinkController::baseUrl($test->org->slug)));

    return (string) $test->post($test->host.$path)->getCookie('as_socio', false)?->getValue();
}

/** @return array{cert: string, key: OpenSSLAsymmetricKey, pem: string} un certificato autofirmato */
function wltCert(string $cn, ?string $ou = null): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $dn = ['commonName' => $cn] + ($ou === null ? [] : ['organizationalUnitName' => $ou]);
    $csr = openssl_csr_new($dn, $key, ['digest_alg' => 'sha256']);
    $cert = openssl_csr_sign($csr, null, $key, 2, ['digest_alg' => 'sha256']);
    $pem = '';
    openssl_x509_export($cert, $pem);

    return ['cert' => $cert, 'key' => $key, 'pem' => $pem];
}

/** @return array{p12: UploadedFile, wwdr: UploadedFile} */
function wltAppleFiles(string $password = 'segreta'): array
{
    $pass = wltCert('Pass Type ID: pass.test.asem', 'TEAM123456');
    $wwdr = wltCert('Apple WWDR finto');
    $p12 = '';
    openssl_pkcs12_export($pass['cert'], $p12, $pass['key'], $password);

    return ['p12' => UploadedFile::fake()->createWithContent('pass.p12', $p12), 'wwdr' => UploadedFile::fake()->createWithContent('wwdr.pem', $wwdr['pem'])];
}

/** @return array{json: UploadedFile, public: string} */
function wltGoogleFile(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $private = '';
    openssl_pkey_export($key, $private);
    $details = openssl_pkey_get_details($key);
    $json = json_encode(['type' => 'service_account', 'client_email' => 'wallet@progetto.iam.gserviceaccount.com', 'private_key' => $private]);

    return ['json' => UploadedFile::fake()->createWithContent('chiave.json', (string) $json), 'public' => (string) ($details['key'] ?? '')];
}

function wltConfirmed(object $test): object
{
    return $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()]);
}

it('è spenta di default: nessun pulsante e i file non esistono', function (): void {
    $cookie = wltCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertOk();
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('wallet.apple', false)->where('wallet.google', false));
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/google')->assertNotFound();
    // Accenderla senza certificati non si può.
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHasErrors('wallet');
});

it('i certificati si caricano solo con la password di conferma e la chiave privata resta cifrata', function (): void {
    $files = wltAppleFiles();
    // Senza la conferma della password non salva nulla.
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0])->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'p12_password' => 'segreta', 'wwdr' => $files['wwdr']])->assertRedirect();
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(0));

    // Password del .p12 sbagliata: errore chiaro, niente salvato.
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => wltAppleFiles()['p12'], 'p12_password' => 'sbagliata', 'wwdr' => wltAppleFiles()['wwdr']])->assertSessionHasErrors('wallet');
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(0));

    $files = wltAppleFiles();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'p12_password' => 'segreta', 'wwdr' => $files['wwdr']])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, function (): void {
        $raw = (string) DB::selectOne("SELECT encode(apple_key_enc, 'hex') AS h FROM app.wallet_settings")->h;
        expect(DB::table('app.wallet_settings')->value('apple_pass_type'))->toBe('pass.test.asem')
            ->and(DB::table('app.wallet_settings')->value('apple_team'))->toBe('TEAM123456')
            ->and($raw)->not->toBe('')->and($raw)->not->toContain(bin2hex('PRIVATE KEY'))->and($raw)->not->toContain(bin2hex(base64_encode('PRIVATE KEY')));
    });
    // La pagina del gestionale dice solo cosa è caricato, mai la chiave.
    $this->actingAs($this->owner)->get('/gestionale/area-soci/app')->assertInertia(fn (Assert $p) => $p->where('wallet.apple.pass_type', 'pass.test.asem')->where('wallet.google', null)->missing('wallet.apple.key'));
});

it('con Apple acceso il socio scarica la tessera: zip con manifesto coerente, firma e codice QR', function (): void {
    $files = wltAppleFiles();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'p12_password' => 'segreta', 'wwdr' => $files['wwdr']])->assertSessionHas('status');
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHas('status');
    $cookie = wltCookie($this);

    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('wallet.apple', true)->where('wallet.google', false));
    $r = $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertOk()->assertHeader('Content-Type', 'application/vnd.apple.pkpass');
    $tmp = tempnam(sys_get_temp_dir(), 'wlt');
    file_put_contents($tmp, $r->baseResponse->getContent());
    $zip = new ZipArchive;
    expect($zip->open($tmp))->toBeTrue();
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
    $pass = json_decode((string) $zip->getFromName('pass.json'), true);
    $signature = (string) $zip->getFromName('signature');
    foreach ($manifest as $name => $sha) {
        expect(sha1((string) $zip->getFromName($name)))->toBe($sha);
    }
    $zip->close();
    @unlink($tmp);

    expect(array_keys($manifest))->toContain('pass.json', 'icon.png', 'icon@2x.png', 'icon@3x.png')
        ->and($pass['passTypeIdentifier'])->toBe('pass.test.asem')->and($pass['teamIdentifier'])->toBe('TEAM123456')
        ->and($pass['generic']['primaryFields'][0]['value'])->toBe('Anna Verdi')->and($pass['organizationName'])->toBe('Circolo Wallet')
        ->and($pass['barcodes'][0]['message'])->toContain('/area/verifica/')
        ->and($signature)->not->toBe('')->and($signature[0])->toBe("\x30");
});

it('con Google acceso il socio va al link «Salva su Google Wallet» con un JWT firmato', function (): void {
    $g = wltGoogleFile();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/google', ['issuer' => '3388000000012345678', 'json' => $g['json']])->assertSessionHas('status');
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHas('status');
    $cookie = wltCookie($this);

    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('wallet.google', true)->where('wallet.apple', false));
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertNotFound();
    $loc = (string) $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/google')->assertRedirect()->headers->get('Location');
    expect($loc)->toStartWith('https://pay.google.com/gp/v/save/');
    [$h, $c, $s] = explode('.', substr($loc, strlen('https://pay.google.com/gp/v/save/')));
    $claims = json_decode((string) base64_decode(strtr($c, '-_', '+/')), true);
    $obj = $claims['payload']['genericObjects'][0];

    expect(openssl_verify($h.'.'.$c, (string) base64_decode(strtr($s, '-_', '+/')), $g['public'], OPENSSL_ALGO_SHA256))->toBe(1)
        ->and($claims['iss'])->toBe('wallet@progetto.iam.gserviceaccount.com')->and($claims['origins'])->toBe([$this->host])
        ->and($obj['id'])->toStartWith('3388000000012345678.asem_p')->and($obj['header']['defaultValue']['value'])->toBe('Anna Verdi')
        ->and($obj['barcode']['type'])->toBe('QR_CODE')
        ->and(strlen($loc) - strlen('https://pay.google.com/gp/v/save/'))->toBeLessThanOrEqual(GoogleWallet::MAX_JWT);
});

it('togliere i certificati cancella tutto e spegne la funzione', function (): void {
    $files = wltAppleFiles();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'p12_password' => 'segreta', 'wwdr' => $files['wwdr']])->assertSessionHas('status');
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHas('status');
    // Senza la conferma della password non toglie nulla.
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0])->delete('/gestionale/area-soci/wallet')->assertRedirect();
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(1));

    wltConfirmed($this)->delete('/gestionale/area-soci/wallet')->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(0));
    $cookie = wltCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertNotFound();
});

it('chi non ha il permesso sulle impostazioni non tocca la tessera nel telefono', function (): void {
    $viewer = $this->createUser('viewer@example.com', twoFactor: true);
    $this->addOperator($this->org, $viewer, OrgRole::Employee);
    $files = wltAppleFiles();
    $this->actingAs($viewer)->withSession(['auth.password_confirmed_at' => time()])->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'p12_password' => 'segreta', 'wwdr' => $files['wwdr']])->assertForbidden();
    $this->actingAs($viewer)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertForbidden();
});

it('senza l\'add-on App dei soci il Wallet non esiste: rotte dei soci e della segreteria 404, pulsanti nascosti', function (): void {
    $files = wltAppleFiles();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'p12_password' => 'segreta', 'wwdr' => $files['wwdr']])->assertSessionHas('status');
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHas('status');
    $cookie = wltCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertOk();

    config(['saas.member_app.enabled' => false]);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/google')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('wallet.apple', false)->where('wallet.google', false));
    $this->actingAs($this->owner)->get('/gestionale/area-soci/app')->assertNotFound();
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => false])->assertNotFound();
    $files = wltAppleFiles();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'p12_password' => 'segreta', 'wwdr' => $files['wwdr']])->assertNotFound();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/google', ['issuer' => '1', 'json' => wltGoogleFile()['json']])->assertNotFound();
    wltConfirmed($this)->delete('/gestionale/area-soci/wallet')->assertNotFound();
    // La pagina dei pagamenti online non porta più nulla del Wallet.
    $this->actingAs($this->owner)->get('/gestionale/pagamenti-online')->assertInertia(fn (Assert $p) => $p->missing('wallet'));
});

it('un .p12 che il server non apre rimanda ai PEM, e certificato + chiave in PEM si caricano al suo posto, cifrati', function (): void {
    // Un .p12 «vecchio» (RC2/3DES con OpenSSL 3) non si legge: qui lo simula un file non apribile.
    $wwdr = wltAppleFiles()['wwdr'];
    $old = UploadedFile::fake()->createWithContent('vecchio.p12', random_bytes(300));
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => $old, 'p12_password' => 'segreta', 'wwdr' => $wwdr])->assertSessionHasErrors('wallet');
    expect(session('errors')->first('wallet'))->toContain('formato PEM');

    $pass = wltCert('Pass Type ID: pass.test.asem', 'TEAM123456');
    $keyPem = '';
    openssl_pkey_export($pass['key'], $keyPem);
    $post = static fn (array $extra) => wltConfirmed(test())->post('/gestionale/area-soci/wallet/apple', $extra + ['wwdr' => wltAppleFiles()['wwdr']]);

    // Senza chiave, o con una chiave che non è una chiave: errore e niente salvato.
    $post(['cert' => UploadedFile::fake()->createWithContent('c.pem', $pass['pem'])])->assertSessionHasErrors('key');
    $post(['cert' => UploadedFile::fake()->createWithContent('c.pem', $pass['pem']), 'key' => UploadedFile::fake()->createWithContent('k.pem', 'non è una chiave')])->assertSessionHasErrors('wallet');
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(0));

    $post(['cert' => UploadedFile::fake()->createWithContent('c.pem', $pass['pem']), 'key' => UploadedFile::fake()->createWithContent('k.pem', $keyPem)])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, function (): void {
        $raw = (string) DB::selectOne("SELECT encode(apple_key_enc, 'hex') AS h FROM app.wallet_settings")->h;
        expect(DB::table('app.wallet_settings')->value('apple_pass_type'))->toBe('pass.test.asem')->and($raw)->not->toContain(bin2hex('PRIVATE KEY'));
    });
});

it('il gestionale avvisa 30 giorni prima che scada il certificato Apple e dopo la scadenza', function (): void {
    $files = wltAppleFiles();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'p12_password' => 'segreta', 'wwdr' => $files['wwdr']])->assertSessionHas('status');

    $setExpiry = fn (string $when) => $this->orgContext()->run($this->org->id, fn () => DB::table('app.wallet_settings')->update(['apple_expires' => gmdate('Y-m-d', strtotime($when))]));
    $apple = fn () => $this->actingAs($this->owner)->get('/gestionale/area-soci/app');

    $setExpiry('+200 days');
    $apple()->assertInertia(fn (Assert $p) => $p->where('wallet.apple.ok', true)->where('wallet.apple.warn', false)->where('wallet.apple.days_left', 200));
    $setExpiry('+30 days');
    $apple()->assertInertia(fn (Assert $p) => $p->where('wallet.apple.ok', true)->where('wallet.apple.warn', true)->where('wallet.apple.days_left', 30));
    $setExpiry('+31 days');
    $apple()->assertInertia(fn (Assert $p) => $p->where('wallet.apple.warn', false));
    $setExpiry('+1 day');
    $apple()->assertInertia(fn (Assert $p) => $p->where('wallet.apple.warn', true)->where('wallet.apple.days_left', 1));
    $setExpiry('-2 days');
    $apple()->assertInertia(fn (Assert $p) => $p->where('wallet.apple.ok', false)->where('wallet.apple.warn', false)->where('wallet.apple.days_left', -2));
});
