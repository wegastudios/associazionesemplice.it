<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

use App\Modules\AreaSoci\Models\WalletSettings;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgSettings;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Tessera nel telefono (Apple Wallet e Google Wallet): spenta di default, per associazione. Ogni associazione usa i propri
 * certificati (Apple Developer, Google Cloud); le chiavi private stanno cifrate, mai nei log. Nessuna chiamata verso Apple o Google.
 *
 * @phpstan-import-type Card from ApplePass
 */
final readonly class MemberWallet
{
    public const ENABLED = 'area.wallet_enabled';

    /** Colore della tessera nel telefono (blu scuro, leggibile con testo bianco). */
    public const COLOR = '#1f4e79';

    public function __construct(private OrgSettings $settings, private AuditLog $audit, private AddOns $addOns) {}

    public function setting(): bool
    {
        return $this->settings->get(self::ENABLED, false) === true;
    }

    public function enabled(): bool
    {
        return $this->setting() && WalletCredentials::supported() && $this->addOns->enabled(Feature::MemberApp);
    }

    public function appleReady(): bool
    {
        $s = WalletSettings::query()->first();

        return $this->enabled() && $s !== null && $s->apple_key !== null && $s->apple_cert_pem !== null && $s->apple_wwdr_pem !== null && ! $this->expired($s->apple_expires);
    }

    public function googleReady(): bool
    {
        $s = WalletSettings::query()->first();

        return $this->enabled() && $s !== null && $s->google_key !== null && $s->google_email !== null && $s->google_issuer !== null;
    }

    private function expired(?string $date): bool
    {
        return $date !== null && $date < gmdate('Y-m-d');
    }

    /** Giorni prima della scadenza del certificato Apple da cui il gestionale avvisa. */
    public const EXPIRY_WARN_DAYS = 30;

    /** Giorni che mancano alla scadenza del certificato Apple (negativi se è scaduto); null se non c'è una data. */
    private function daysLeft(?string $date): ?int
    {
        if ($date === null || $date === '') {
            return null;
        }
        $end = strtotime($date.' 00:00:00 UTC');

        return $end === false ? null : (int) floor(($end - strtotime(gmdate('Y-m-d').' 00:00:00 UTC')) / 86400);
    }

    /** @return array{enabled: bool, supported: bool, apple: array{ok: bool, pass_type: string, team: string, expires: string, days_left: int|null, warn: bool}|null, google: array{ok: bool, issuer: string, email: string}|null} (mai le chiavi) */
    public function status(): array
    {
        $s = WalletSettings::query()->first();
        $apple = $s !== null && $s->apple_key !== null && $s->apple_cert_pem !== null && $s->apple_wwdr_pem !== null
            ? ['ok' => ! $this->expired($s->apple_expires), 'pass_type' => (string) $s->apple_pass_type, 'team' => (string) $s->apple_team, 'expires' => (string) $s->apple_expires,
                'days_left' => $this->daysLeft($s->apple_expires), 'warn' => ! $this->expired($s->apple_expires) && ($this->daysLeft($s->apple_expires) ?? PHP_INT_MAX) <= self::EXPIRY_WARN_DAYS] : null;
        $google = $s !== null && $s->google_key !== null && $s->google_email !== null
            ? ['ok' => true, 'issuer' => (string) $s->google_issuer, 'email' => (string) $s->google_email] : null;

        return ['enabled' => $this->setting(), 'supported' => WalletCredentials::supported(), 'apple' => $apple, 'google' => $google];
    }

    public function setEnabled(bool $on): void
    {
        $this->settings->set(self::ENABLED, $on);
        $this->audit->record('wallet.enabled', 'app.wallet_settings', null, ['enabled' => $on]);
    }

    private function row(): WalletSettings
    {
        return WalletSettings::query()->first() ?? WalletSettings::query()->create([]);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function saveApple(string $p12, #[SensitiveParameter] string $password, string $wwdr): void
    {
        $this->storeApple(WalletCredentials::fromP12($p12, $password), $wwdr);
    }

    /**
     * Certificato e chiave privata in PEM (in alternativa al .p12, che con OpenSSL 3 non si apre se è cifrato con algoritmi
     * vecchi, come li esporta Accesso Portachiavi). La chiave si cifra come per il .p12 e non tocca il disco.
     *
     * @throws InvalidArgumentException
     */
    public function saveApplePem(string $cert, #[SensitiveParameter] string $key, string $wwdr): void
    {
        $this->storeApple(WalletCredentials::fromPem($cert, $key), $wwdr);
    }

    /**
     * @param  array{cert: string, key: string}  $pair
     *
     * @throws InvalidArgumentException
     */
    private function storeApple(#[SensitiveParameter] array $pair, string $wwdr): void
    {
        if (! WalletCredentials::supported()) {
            throw new InvalidArgumentException('Questo server non può creare le tessere per Apple Wallet (servono le estensioni zip e openssl di PHP).');
        }
        WalletCredentials::checkPair($pair['cert'], $pair['key']);
        $info = WalletCredentials::certInfo($pair['cert']);
        if ($info['pass_type'] === '' || $info['team'] === '') {
            throw new InvalidArgumentException('Questo non è un certificato «Pass Type ID» di Apple: non contiene l\'identificativo del pass.');
        }
        if ($info['expires'] !== '' && $info['expires'] < gmdate('Y-m-d')) {
            throw new InvalidArgumentException('Il certificato è scaduto: scaricane uno nuovo dal tuo account Apple Developer.');
        }
        $wwdrPem = WalletCredentials::toPem($wwdr);
        if (@openssl_x509_read($wwdrPem) === false) {
            throw new InvalidArgumentException('Il certificato intermedio WWDR non è valido.');
        }
        $this->row()->update([
            'apple_pass_type' => $info['pass_type'], 'apple_team' => $info['team'], 'apple_cert_pem' => $pair['cert'], 'apple_wwdr_pem' => $wwdrPem,
            'apple_expires' => $info['expires'] === '' ? null : $info['expires'], 'apple_key' => $pair['key'],
        ]);
        $this->audit->record('wallet.apple_saved', 'app.wallet_settings', null, ['pass_type' => $info['pass_type'], 'expires' => $info['expires']]);
    }

    /** @throws InvalidArgumentException */
    public function saveGoogle(string $issuer, #[SensitiveParameter] string $json): void
    {
        $issuer = (string) preg_replace('/[^0-9]/', '', $issuer);
        if ($issuer === '') {
            throw new InvalidArgumentException('L\'ID emittente di Google Wallet è un numero: lo trovi nella console di Google Wallet.');
        }
        $g = WalletCredentials::googleFromJson($json);
        $this->row()->update(['google_issuer' => $issuer, 'google_email' => $g['email'], 'google_key' => $g['key']]);
        $this->audit->record('wallet.google_saved', 'app.wallet_settings', null, ['issuer' => $issuer]);
    }

    /** Toglie i certificati e le chiavi e spegne la funzione. */
    public function clear(): void
    {
        WalletSettings::query()->delete();
        $this->settings->set(self::ENABLED, false);
        $this->audit->record('wallet.cleared', 'app.wallet_settings', null, []);
    }

    /**
     * @param  Card  $card
     *
     * @throws InvalidArgumentException
     */
    public function applePass(array $card): string
    {
        $s = WalletSettings::query()->first();
        if (! $this->appleReady() || $s === null) {
            throw new InvalidArgumentException('Apple Wallet non è configurato.');
        }

        return ApplePass::build(['pass_type' => (string) $s->apple_pass_type, 'team' => (string) $s->apple_team, 'cert' => (string) $s->apple_cert_pem, 'key' => (string) $s->apple_key, 'wwdr' => (string) $s->apple_wwdr_pem], $card);
    }

    /**
     * @param  Card  $card
     *
     * @throws InvalidArgumentException
     */
    public function googleUrl(array $card, string $origin): string
    {
        $s = WalletSettings::query()->first();
        if (! $this->googleReady() || $s === null) {
            throw new InvalidArgumentException('Google Wallet non è configurato.');
        }

        return GoogleWallet::saveUrl(['issuer' => (string) $s->google_issuer, 'email' => (string) $s->google_email, 'key' => (string) $s->google_key], $card, $origin, time());
    }
}
