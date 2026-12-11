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
 * Tessera nel telefono (Apple Wallet e Google Wallet): spenta di default, per associazione. Apple: un solo certificato della
 * piattaforma (PlatformAppleCertificate, file sul server); Google: la chiave dell'ente (cifrata, mai nei log). Nessuna chiamata
 * verso Apple o Google.
 *
 * @phpstan-import-type Card from ApplePass
 */
final readonly class MemberWallet
{
    public const ENABLED = 'area.wallet_enabled';

    /** Colore della tessera nel telefono (blu scuro, leggibile con testo bianco). */
    public const COLOR = '#1f4e79';

    public function __construct(private OrgSettings $settings, private AuditLog $audit, private AddOns $addOns, private PlatformAppleCertificate $apple) {}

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
        return $this->enabled() && $this->apple->ready();
    }

    public function googleReady(): bool
    {
        $s = WalletSettings::query()->first();

        return $this->enabled() && $s !== null && $s->google_key !== null && $s->google_email !== null && $s->google_issuer !== null;
    }

    /** @return array{enabled: bool, supported: bool, apple: array{ok: bool}, google: array{ok: bool, issuer: string, email: string}|null} (mai le chiavi; Apple è della piattaforma: «ok» = pronto a firmare) */
    public function status(): array
    {
        $s = WalletSettings::query()->first();
        $google = $s !== null && $s->google_key !== null && $s->google_email !== null
            ? ['ok' => true, 'issuer' => (string) $s->google_issuer, 'email' => (string) $s->google_email] : null;

        return ['enabled' => $this->setting(), 'supported' => WalletCredentials::supported(), 'apple' => ['ok' => $this->apple->ready()], 'google' => $google];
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

    /** Toglie la chiave di Google dell'ente e spegne la funzione (il certificato di Apple è della piattaforma e non si tocca). */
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
        $loaded = $this->appleReady() ? $this->apple->load() : null;
        if ($loaded === null) {
            throw new InvalidArgumentException('Apple Wallet non è configurato.');
        }

        return ApplePass::build(['pass_type' => $loaded['pass_type'], 'team' => $loaded['team'], 'cert' => $loaded['cert'], 'key' => $loaded['key'], 'wwdr' => $loaded['wwdr']], $card);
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
