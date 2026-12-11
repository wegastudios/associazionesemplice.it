<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;
use InvalidArgumentException;
use Throwable;

/**
 * Il certificato di Apple Wallet della piattaforma (uno solo per tutti gli enti): si legge dai file indicati in
 * config/wallet.php. Mai nel database, mai nei log; i messaggi d'errore sono per lo staff e non contengono chiavi.
 *
 * @phpstan-type Loaded array{pass_type: string, team: string, cert: string, key: string, wwdr: string, expires: string}
 */
final class PlatformAppleCertificate
{
    /** @var Loaded|null */
    private ?array $loaded = null;

    private ?string $error = null;

    private bool $read = false;

    public function __construct(private readonly Config $config) {}

    /** Ci sono dei percorsi di file in configurazione (anche se poi non si leggono). */
    public function configured(): bool
    {
        return $this->path('p12_path') !== null || $this->path('cert_path') !== null;
    }

    /** @return Loaded|null null se non è configurato o non si legge: il motivo è in problem() */
    public function load(): ?array
    {
        if (! $this->read) {
            $this->read = true;
            try {
                $this->loaded = $this->readFiles();
            } catch (Throwable $e) {
                $this->loaded = null;
                $this->error = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Il certificato di Apple Wallet non si legge.';
            }
        }

        return $this->loaded;
    }

    /** Perché non è pronto, per lo staff; null se è pronto. */
    public function problem(): ?string
    {
        if (! $this->configured()) {
            return 'Il certificato di Apple Wallet non è configurato (WALLET_APPLE_P12_PATH o WALLET_APPLE_CERT_PATH).';
        }
        $this->load();

        return $this->error;
    }

    /** Data di scadenza (Y-m-d) del certificato, se si legge. */
    public function expires(): ?string
    {
        $e = $this->load()['expires'] ?? '';

        return $e === '' ? null : $e;
    }

    /** Giorni che mancano alla scadenza (negativi se è scaduto); null se non si sa. */
    public function daysLeft(): ?int
    {
        $date = $this->expires();
        if ($date === null) {
            return null;
        }
        $end = strtotime($date.' 00:00:00 UTC');
        $today = strtotime(CarbonImmutable::now('UTC')->format('Y-m-d').' 00:00:00 UTC');

        return $end === false || $today === false ? null : (int) floor(($end - $today) / 86400);
    }

    /** Pronto a firmare: si legge, ed è ancora valido. */
    public function ready(): bool
    {
        $left = $this->daysLeft();

        return $this->load() !== null && ($left === null || $left >= 0);
    }

    /** @return Loaded */
    private function readFiles(): array
    {
        if (! $this->configured()) {
            throw new InvalidArgumentException('Il certificato di Apple Wallet non è configurato.');
        }
        $p12 = $this->path('p12_path');
        if ($p12 !== null) {
            $pair = WalletCredentials::fromP12($this->file($p12), $this->secret());
        } else {
            $cert = $this->path('cert_path');
            $key = $this->path('key_path');
            if ($cert === null || $key === null) {
                throw new InvalidArgumentException('Per il certificato in PEM servono sia WALLET_APPLE_CERT_PATH sia WALLET_APPLE_KEY_PATH.');
            }
            $pair = WalletCredentials::fromPem($this->file($cert), $this->file($key));
        }
        WalletCredentials::checkPair($pair['cert'], $pair['key']);
        $info = WalletCredentials::certInfo($pair['cert']);
        if ($info['pass_type'] === '' || $info['team'] === '') {
            throw new InvalidArgumentException('Non è un certificato «Pass Type ID» di Apple: manca l\'identificativo del pass.');
        }
        $wwdrPath = $this->path('wwdr_path') ?? throw new InvalidArgumentException('Manca il certificato intermedio Apple WWDR (WALLET_APPLE_WWDR_PATH).');
        $wwdr = WalletCredentials::toPem($this->file($wwdrPath));
        if (@openssl_x509_read($wwdr) === false) {
            throw new InvalidArgumentException('Il certificato intermedio WWDR non è valido.');
        }

        return ['pass_type' => $info['pass_type'], 'team' => $info['team'], 'cert' => $pair['cert'], 'key' => $pair['key'], 'wwdr' => $wwdr, 'expires' => $info['expires']];
    }

    private function path(string $key): ?string
    {
        $v = $this->config->get('wallet.apple.'.$key);

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    private function secret(): string
    {
        $v = $this->config->get('wallet.apple.p12_password');

        return is_string($v) ? $v : '';
    }

    private function file(string $path): string
    {
        $bytes = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if (! is_string($bytes) || $bytes === '') {
            throw new InvalidArgumentException('Un file del certificato di Apple Wallet non si legge sul server ('.basename($path).').');
        }

        return $bytes;
    }
}
