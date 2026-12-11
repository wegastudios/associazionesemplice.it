<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Console\CheckWalletCertificateCommand;
use App\Modules\AreaSoci\Console\WalletRemindersCommand;
use App\Modules\AreaSoci\Contracts\WalletCertificateHealth;
use App\Modules\AreaSoci\Wallet\AppleCertificateNotice;
use App\Modules\AreaSoci\Wallet\WalletReminderNotice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/*
 * Controllo quotidiano del certificato di Apple Wallet della piattaforma: email allo staff a 60, 30, 14 e 7 giorni dalla
 * scadenza, ogni giorno da scaduto o se non si legge; una sola per tappa. Certificati finti creati qui, dati inventati.
 */

beforeEach(function (): void {
    if (! function_exists('openssl_pkcs12_export')) {
        $this->markTestSkipped('openssl non disponibile');
    }
    config(['saas.staff_issuer.super_admins' => 'admin@example.test']);
    Cache::forget(CheckWalletCertificateCommand::STATE_KEY);
    Cache::forget(WalletRemindersCommand::STATE_PREFIX.'rinnovo');
    Cache::forget(WalletRemindersCommand::STATE_PREFIX.'prova');
    $this->travelBack();
    Notification::fake();
    $this->wcFiles = [];
});

afterEach(function (): void {
    foreach ($this->wcFiles as $f) {
        @unlink($f);
    }
});

/** Imposta il certificato della piattaforma con una scadenza a N giorni da oggi (il certificato resta valido per OpenSSL; «scaduto» si prova spostando l'orologio in avanti). */
function wcCert(object $test, int $days): void
{
    $mk = static function (string $cn, ?string $ou, int $d): array {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => $cn] + ($ou === null ? [] : ['organizationalUnitName' => $ou]), $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, $d, ['digest_alg' => 'sha256']);
        $pem = '';
        openssl_x509_export($cert, $pem);

        return ['cert' => $cert, 'key' => $key, 'pem' => $pem];
    };
    $pass = $mk('Pass Type ID: pass.test.asem', 'TEAM123456', $days);
    $wwdr = $mk('Apple WWDR finto', null, 30);
    $p12 = '';
    openssl_pkcs12_export($pass['cert'], $p12, $pass['key'], 'segreta');
    $write = static function (object $test, string $bytes): string {
        $path = (string) tempnam(sys_get_temp_dir(), 'wcc');
        file_put_contents($path, $bytes);
        $test->wcFiles[] = $path;

        return $path;
    };
    config(['wallet.apple' => ['p12_path' => $write($test, $p12), 'p12_password' => 'segreta', 'cert_path' => null, 'key_path' => null, 'wwdr_path' => $write($test, $wwdr['pem'])]]);
}

it('senza certificato configurato non fa nulla e non scrive a nessuno', function (): void {
    config(['wallet.apple' => ['p12_path' => null, 'p12_password' => null, 'cert_path' => null, 'key_path' => null, 'wwdr_path' => null]]);
    $this->artisan('saas:wallet:check')->expectsOutputToContain('non configurato')->assertSuccessful();
    Notification::assertNothingSent();
});

it('lontano dalla scadenza non avvisa; a 60, 30, 14 e 7 giorni avvisa una volta per tappa', function (): void {
    wcCert($this, 200);
    $this->artisan('saas:wallet:check')->expectsOutputToContain('ok:')->assertSuccessful();
    Notification::assertNothingSent();

    wcCert($this, 60);
    $this->artisan('saas:wallet:check')->assertSuccessful();
    $this->artisan('saas:wallet:check')->expectsOutputToContain('già mandato')->assertSuccessful(); // lo stesso giorno: una sola email
    Notification::assertSentOnDemandTimes(AppleCertificateNotice::class, 1);

    foreach ([30, 14, 7] as $i => $days) {
        wcCert($this, $days);
        $this->artisan('saas:wallet:check')->assertSuccessful();
        Notification::assertSentOnDemandTimes(AppleCertificateNotice::class, $i + 2);
    }
});

it('l\'email parte ai super amministratori, dice i giorni e la data, e non contiene chiavi', function (): void {
    wcCert($this, 14);
    $this->artisan('saas:wallet:check')->assertSuccessful();
    Notification::assertSentOnDemand(AppleCertificateNotice::class, function (AppleCertificateNotice $n, array $channels, object $notifiable): bool {
        $mail = $n->toMail($notifiable);
        $text = $mail->subject.' '.implode(' ', $mail->introLines);

        return $notifiable->routes['mail'] === ['admin@example.test'] && $n->days === 14 && $n->expires === gmdate('Y-m-d', strtotime('+14 days'))
            && str_contains($mail->subject, 'scade tra 14 giorni') && ! str_contains($text, 'PRIVATE') && ! str_contains($text, 'segreta');
    });
});

it('rinnovato il certificato (nuova data) si riparte da capo', function (): void {
    wcCert($this, 7);
    $this->artisan('saas:wallet:check')->assertSuccessful();
    wcCert($this, 365); // rinnovo: nessun avviso, e la memoria della tappa si cancella
    $this->artisan('saas:wallet:check')->assertSuccessful();
    expect(Cache::get(CheckWalletCertificateCommand::STATE_KEY))->toBeNull();
    wcCert($this, 7); // l'anno dopo: di nuovo avvisa
    $this->artisan('saas:wallet:check')->assertSuccessful();
    Notification::assertSentOnDemandTimes(AppleCertificateNotice::class, 2);
});

it('se il certificato non si legge avvisa (una volta al giorno) e il comando segnala l\'errore', function (): void {
    wcCert($this, 100);
    config(['wallet.apple.p12_password' => 'sbagliata']);
    $this->artisan('saas:wallet:check')->assertFailed();
    $this->artisan('saas:wallet:check')->assertFailed();
    Notification::assertSentOnDemandTimes(AppleCertificateNotice::class, 1);
    Notification::assertSentOnDemand(AppleCertificateNotice::class, fn (AppleCertificateNotice $n): bool => $n->kind === AppleCertificateNotice::PROBLEM && ! str_contains((string) $n->reason, 'segreta'));
});

it('da scaduto avvisa ogni giorno, una volta al giorno', function (): void {
    wcCert($this, 100);
    $this->travelTo(CarbonImmutable::now('UTC')->addDays(200)); // il certificato è scaduto da 100 giorni
    $this->artisan('saas:wallet:check')->assertFailed();
    $this->artisan('saas:wallet:check')->assertFailed();
    Notification::assertSentOnDemandTimes(AppleCertificateNotice::class, 1);
    Notification::assertSentOnDemand(AppleCertificateNotice::class, fn (AppleCertificateNotice $n): bool => $n->kind === AppleCertificateNotice::EXPIRED);
    $this->travelTo(CarbonImmutable::now('UTC')->addDay());
    $this->artisan('saas:wallet:check')->assertFailed();
    Notification::assertSentOnDemandTimes(AppleCertificateNotice::class, 2);
});

it('è pianificato ogni giorno', function (): void {
    $found = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'saas:wallet:check'));
    expect($found)->not->toBeNull()->and($found->expression)->toBe('40 7 * * *');
});

it('saas:health avvisa se il certificato scade entro 30 giorni o non si legge, e tace se manca o è lontano', function (): void {
    config(['wallet.apple' => ['p12_path' => null, 'p12_password' => null, 'cert_path' => null, 'key_path' => null, 'wwdr_path' => null]]);
    WalletCertificateHealth::check(); // non configurato: nessun avviso
    wcCert($this, 100);
    WalletCertificateHealth::check();
    wcCert($this, 20);
    expect(fn () => WalletCertificateHealth::check())->toThrow(RuntimeException::class, 'scade tra 20 giorni');
    config(['wallet.apple.p12_password' => 'sbagliata']);
    expect(fn () => WalletCertificateHealth::check())->toThrow(RuntimeException::class, '.p12');
});

it('promemoria: il rinnovo di Apple Developer a 60/30/14/7 giorni, poi ogni giorno da scaduto; senza data non parte', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 08:00:00', 'UTC')); // fuori dalla prima settimana del trimestre: la prova non c'entra
    $on = static fn (int $days): string => CarbonImmutable::now('UTC')->addDays($days)->format('Y-m-d');
    config(['wallet.reminders.developer_renews_on' => null, 'wallet.reminders.renewer' => 'Luca']);
    $this->artisan('saas:wallet:reminders')->expectsOutputToContain('saltato')->assertSuccessful();
    Notification::assertNothingSent();

    config(['wallet.reminders.developer_renews_on' => $on(120)]);
    $this->artisan('saas:wallet:reminders')->assertSuccessful();
    Notification::assertNothingSent();

    config(['wallet.reminders.developer_renews_on' => $on(50)]);
    $this->artisan('saas:wallet:reminders')->assertSuccessful();
    $this->artisan('saas:wallet:reminders')->assertSuccessful(); // stessa tappa: una sola email
    Notification::assertSentOnDemandTimes(WalletReminderNotice::class, 1);
    Notification::assertSentOnDemand(WalletReminderNotice::class, function (WalletReminderNotice $n, array $channels, object $notifiable): bool {
        $text = implode(' ', $n->toMail($notifiable)->introLines);

        return $n->kind === WalletReminderNotice::RENEWAL && $n->days === 50 && str_contains($text, 'Chi rinnova: Luca.');
    });

    config(['wallet.reminders.developer_renews_on' => $on(10)]);
    $this->artisan('saas:wallet:reminders')->assertSuccessful();
    Notification::assertSentOnDemandTimes(WalletReminderNotice::class, 2);

    config(['wallet.reminders.developer_renews_on' => $on(-2)]);
    $this->artisan('saas:wallet:reminders')->assertSuccessful();
    Notification::assertSentOnDemand(WalletReminderNotice::class, fn (WalletReminderNotice $n): bool => $n->kind === WalletReminderNotice::OVERDUE);
});

it('promemoria: la prova trimestrale parte la prima settimana del trimestre, una volta', function (): void {
    config(['wallet.reminders.developer_renews_on' => null]);
    $this->travelTo(CarbonImmutable::parse('2027-01-05 08:00:00', 'UTC'));
    $this->artisan('saas:wallet:reminders')->assertSuccessful();
    $this->artisan('saas:wallet:reminders')->assertSuccessful();
    Notification::assertSentOnDemandTimes(WalletReminderNotice::class, 1);
    Notification::assertSentOnDemand(WalletReminderNotice::class, fn (WalletReminderNotice $n): bool => $n->kind === WalletReminderNotice::TEST);
});

it('promemoria: fuori dalla prima settimana del trimestre la prova non parte', function (): void {
    config(['wallet.reminders.developer_renews_on' => null]);
    $this->travelTo(CarbonImmutable::parse('2027-02-10 08:00:00', 'UTC'));
    $this->artisan('saas:wallet:reminders')->assertSuccessful();
    Notification::assertNothingSent();
});
