<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Wallet\GoogleWallet;
use App\Modules\AreaSoci\Wallet\PlatformAppleCertificate;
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

afterEach(function (): void {
    foreach (wltTemp() as $f) {
        @unlink($f);
    }
});

/**
 * File temporanei dei certificati di prova (chiavi finte, create qui): si tolgono a fine prova.
 *
 * @return list<string>
 */
function wltTemp(?string $add = null): array
{
    static $files = [];
    if ($add !== null) {
        $files[] = $add;
    }

    return $files;
}

/** @return array{cert: string, key: OpenSSLAsymmetricKey, pem: string} un certificato autofirmato */
function wltCert(string $cn, ?string $ou = null, int $days = 2): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $dn = ['commonName' => $cn] + ($ou === null ? [] : ['organizationalUnitName' => $ou]);
    $csr = openssl_csr_new($dn, $key, ['digest_alg' => 'sha256']);
    $cert = openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256']);
    $pem = '';
    openssl_x509_export($cert, $pem);

    return ['cert' => $cert, 'key' => $key, 'pem' => $pem];
}

/**
 * Il certificato di Apple Wallet della piattaforma: due file nel server (qui in /tmp) e i percorsi in configurazione.
 *
 * @return array{p12: string, wwdr: string}
 */
function wltPlatformApple(int $days = 2, string $password = 'segreta', bool $pem = false): array
{
    $pass = wltCert('Pass Type ID: pass.test.asem', 'TEAM123456', $days);
    $wwdr = wltCert('Apple WWDR finto');
    $write = static function (string $bytes): string {
        $path = (string) tempnam(sys_get_temp_dir(), 'wlt');
        file_put_contents($path, $bytes);
        wltTemp($path);

        return $path;
    };
    $paths = ['p12' => '', 'wwdr' => $write($wwdr['pem'])];
    if ($pem) {
        $key = '';
        openssl_pkey_export($pass['key'], $key);
        config(['wallet.apple' => ['p12_path' => null, 'p12_password' => null, 'cert_path' => $write($pass['pem']), 'key_path' => $write($key), 'wwdr_path' => $paths['wwdr']]]);
    } else {
        $p12 = '';
        openssl_pkcs12_export($pass['cert'], $p12, $pass['key'], $password);
        $paths['p12'] = $write($p12);
        config(['wallet.apple' => ['p12_path' => $paths['p12'], 'p12_password' => $password, 'cert_path' => null, 'key_path' => null, 'wwdr_path' => $paths['wwdr']]]);
    }

    return $paths;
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
    // Senza certificato della piattaforma né chiave di Google non c'è nulla da accendere.
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHasErrors('wallet');
});

it('la chiave di Google si carica solo con la password di conferma e resta cifrata; l\'ente non carica nulla di Apple', function (): void {
    $g = wltGoogleFile();
    // Senza la conferma della password non salva nulla.
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0])->post('/gestionale/area-soci/wallet/google', ['issuer' => '3388000000012345678', 'json' => $g['json']])->assertRedirect();
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(0));

    // Un file che non è la chiave di un account di servizio: errore chiaro, niente salvato.
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/google', ['issuer' => '3388000000012345678', 'json' => UploadedFile::fake()->createWithContent('x.json', '{}')])->assertSessionHasErrors('wallet');
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(0));

    wltConfirmed($this)->post('/gestionale/area-soci/wallet/google', ['issuer' => '3388000000012345678', 'json' => wltGoogleFile()['json']])->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, function (): void {
        $raw = (string) DB::selectOne("SELECT encode(google_key_enc, 'hex') AS h FROM app.wallet_settings")->h;
        expect($raw)->not->toBe('')->and($raw)->not->toContain(bin2hex('PRIVATE KEY'))->and($raw)->not->toContain(bin2hex(base64_encode('PRIVATE KEY')));
    });
    // La pagina del gestionale dice solo cosa è caricato, mai la chiave.
    $this->actingAs($this->owner)->get('/gestionale/area-soci/app')->assertInertia(fn (Assert $p) => $p->where('wallet.google.email', 'wallet@progetto.iam.gserviceaccount.com')->where('wallet.apple.ok', false)->missing('wallet.google.key'));

    // L'ente non ha più nessuna rotta per caricare certificati Apple: è della piattaforma.
    $files = ['p12' => UploadedFile::fake()->createWithContent('pass.p12', 'x'), 'wwdr' => UploadedFile::fake()->createWithContent('wwdr.pem', 'x')];
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/apple', ['p12' => $files['p12'], 'wwdr' => $files['wwdr']])->assertNotFound();
});

it('con Apple acceso il socio scarica la tessera: zip con manifesto coerente, firma e codice QR', function (): void {
    wltPlatformApple();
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

it('togliere la chiave di Google cancella la riga e spegne la funzione; Apple, della piattaforma, resta', function (): void {
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/google', ['issuer' => '3388000000012345678', 'json' => wltGoogleFile()['json']])->assertSessionHas('status');
    wltPlatformApple();
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHas('status');
    // Senza la conferma della password non toglie nulla.
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => 0])->delete('/gestionale/area-soci/wallet')->assertRedirect();
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(1));

    wltConfirmed($this)->delete('/gestionale/area-soci/wallet')->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.wallet_settings')->count())->toBe(0));
    $cookie = wltCookie($this);
    // La funzione è spenta per l'ente (anche per Apple) finché non la riaccende.
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertNotFound();
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHas('status');
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertOk();
});

it('chi non ha il permesso sulle impostazioni non tocca la tessera nel telefono', function (): void {
    $viewer = $this->createUser('viewer@example.com', twoFactor: true);
    $this->addOperator($this->org, $viewer, OrgRole::Employee);
    $this->actingAs($viewer)->withSession(['auth.password_confirmed_at' => time()])->post('/gestionale/area-soci/wallet/google', ['issuer' => '1', 'json' => wltGoogleFile()['json']])->assertForbidden();
    $this->actingAs($viewer)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertForbidden();
});

it('senza l\'add-on App dei soci il Wallet non esiste: rotte dei soci e della segreteria 404, pulsanti nascosti', function (): void {
    wltPlatformApple();
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => true])->assertSessionHas('status');
    $cookie = wltCookie($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertOk();

    config(['saas.member_app.enabled' => false]);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/apple')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area/wallet/google')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->host.'/area')->assertInertia(fn (Assert $p) => $p->where('wallet.apple', false)->where('wallet.google', false));
    $this->actingAs($this->owner)->get('/gestionale/area-soci/app')->assertNotFound();
    $this->actingAs($this->owner)->put('/gestionale/area-soci/wallet', ['enabled' => false])->assertNotFound();
    wltConfirmed($this)->post('/gestionale/area-soci/wallet/google', ['issuer' => '1', 'json' => wltGoogleFile()['json']])->assertNotFound();
    wltConfirmed($this)->delete('/gestionale/area-soci/wallet')->assertNotFound();
    // La pagina dei pagamenti online non porta più nulla del Wallet.
    $this->actingAs($this->owner)->get('/gestionale/pagamenti-online')->assertInertia(fn (Assert $p) => $p->missing('wallet'));
});

it('il certificato della piattaforma si legge anche da certificato e chiave in PEM; senza file o con file rotti non è pronto e dice perché', function (): void {
    $cert = app(PlatformAppleCertificate::class);
    config(['wallet.apple' => ['p12_path' => null, 'p12_password' => null, 'cert_path' => null, 'key_path' => null, 'wwdr_path' => null]]);
    expect($cert->configured())->toBeFalse()->and($cert->problem())->toContain('non è configurato');

    wltPlatformApple(pem: true);
    $pem = new PlatformAppleCertificate(app('config'));
    expect($pem->ready())->toBeTrue()->and($pem->problem())->toBeNull()->and($pem->load()['pass_type'] ?? '')->toBe('pass.test.asem')->and($pem->load()['team'] ?? '')->toBe('TEAM123456');

    // Un .p12 che il server non apre (qui: byte a caso) o con la password sbagliata: non pronto, messaggio senza chiavi.
    wltPlatformApple(password: 'segreta');
    config(['wallet.apple.p12_password' => 'sbagliata']);
    $wrong = new PlatformAppleCertificate(app('config'));
    expect($wrong->ready())->toBeFalse()->and((string) $wrong->problem())->toContain('.p12')->and((string) $wrong->problem())->not->toContain('PRIVATE');
    config(['wallet.apple.p12_password' => 'segreta', 'wallet.apple.wwdr_path' => '/non/esiste.pem']);
    $missing = new PlatformAppleCertificate(app('config'));
    expect($missing->ready())->toBeFalse()->and((string) $missing->problem())->toContain('non si legge');
});

it('la scadenza del certificato della piattaforma si legge dal certificato: giorni che mancano e data', function (): void {
    $this->travelBack();
    wltPlatformApple(days: 40);
    $cert = new PlatformAppleCertificate(app('config'));
    expect($cert->daysLeft())->toBeGreaterThanOrEqual(39)->toBeLessThanOrEqual(40)
        ->and($cert->expires())->toBe(gmdate('Y-m-d', strtotime('+40 days')))->and($cert->ready())->toBeTrue();
    // Apple acceso sulla pagina dell'ente: pronto, e nessun dato del certificato arriva al browser.
    $this->actingAs($this->owner)->get('/gestionale/area-soci/app')->assertInertia(fn (Assert $p) => $p->where('wallet.apple.ok', true)->missing('wallet.apple.pass_type')->missing('wallet.apple.expires')->missing('wallet.apple.key'));
});
