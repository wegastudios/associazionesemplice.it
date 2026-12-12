<?php

declare(strict_types=1);

namespace App\Modules\Core\Platform;

use Illuminate\Contracts\Config\Repository;
use Throwable;

/**
 * All'avvio porta le impostazioni della piattaforma nella configurazione (prendono il posto del file d'ambiente) e
 * applica i ripieghi: cache su database se Redis non c'è; chiave principale locale se il servizio chiavi non è
 * configurato, ma allora la piattaforma è «in prova» e il portale non può creare associazioni vere.
 */
final readonly class PlatformConfig
{
    public function __construct(
        private PlatformSettings $settings,
        private Repository $config,
    ) {}

    /** @return list<string> avvisi sui ripieghi in uso (anche per il controllo di salute) */
    public function apply(): array
    {
        try {
            $s = $this->settings->all();
        } catch (Throwable) {
            $s = []; // database non raggiungibile o non ancora migrato: restano i valori del file d'ambiente
        }
        $c = $this->config;
        $set = static function (string $configKey, ?string $value) use ($c): void {
            if ($value !== null && $value !== '') {
                $c->set($configKey, $value);
            }
        };

        // Posta.
        $set('mail.mailers.smtp.host', $s['mail.host'] ?? null);
        if (isset($s['mail.port'])) {
            $c->set('mail.mailers.smtp.port', (int) $s['mail.port']);
        }
        if (isset($s['mail.encryption'])) {
            $c->set('mail.mailers.smtp.scheme', match ($s['mail.encryption']) {
                'ssl' => 'smtps', 'tls' => 'smtp', default => null,
            });
        }
        $set('mail.mailers.smtp.username', $s['mail.username'] ?? null);
        $set('mail.mailers.smtp.password', $s['mail.password'] ?? null);
        $set('mail.from.address', $s['mail.from_address'] ?? null);
        $set('mail.from.name', $s['mail.from_name'] ?? null);
        if (isset($s['mail.host'])) {
            $c->set('mail.default', 'smtp');
        }

        // Spazio dei backup: se c'è il server SFTP nelle impostazioni, il disco dei backup diventa quello.
        if (isset($s['backup.sftp_host'])) {
            $c->set('filesystems.disks.backups', array_filter([
                'driver' => 'sftp',
                'host' => $s['backup.sftp_host'],
                'port' => (int) ($s['backup.sftp_port'] ?? 22),
                'username' => $s['backup.sftp_username'] ?? null,
                'privateKey' => $s['backup.sftp_private_key'] ?? null,
                'passphrase' => $s['backup.sftp_passphrase'] ?? null,
                'password' => $s['backup.sftp_password'] ?? null,
                'hostFingerprint' => $s['backup.sftp_fingerprint'] ?? null,
                'root' => $s['backup.sftp_root'] ?? '/backups',
                'visibility' => 'private',
                'timeout' => 20,
            ], static fn (mixed $v): bool => $v !== null));
        }

        // Copia esterna (4/12/2026): un disco a parte, in aggiunta a quello dei backup. Senza impronta dell'host non si
        // costruisce: ci si collegherebbe a qualunque server risponda a quel nome. Attiva solo con la conferma UE.
        $c->set('saas.backup.external.active', false);
        if (isset($s['external.host'], $s['external.fingerprint'])) {
            $c->set('filesystems.disks.backups_external', array_filter([
                'driver' => 'sftp',
                'host' => $s['external.host'],
                'port' => (int) ($s['external.port'] ?? 22),
                'username' => $s['external.username'] ?? null,
                'privateKey' => $s['external.private_key'] ?? null,
                'passphrase' => $s['external.passphrase'] ?? null,
                'password' => $s['external.password'] ?? null,
                'hostFingerprint' => $s['external.fingerprint'],
                'root' => $s['external.root'] ?? '/backups',
                'visibility' => 'private',
                'timeout' => 20,
                'throw' => true,
            ], static fn (mixed $v): bool => $v !== null));
            $c->set('saas.backup.external.active', ($s['external.active'] ?? '') === '1' && ($s['external.in_eu'] ?? '') === '1');
        }

        // Servizio chiavi.
        $set('saas.crypto.service_url', $s['keys.service_url'] ?? null);
        $set('saas.crypto.signing_key', $s['keys.signing_key'] ?? null);

        // Dominio personalizzato: nameserver della delega e ore di attesa.
        if (isset($s['domains.nameservers'])) {
            $c->set('saas.domains.nameservers', array_values(array_filter(
                array_map('trim', explode(',', str_replace([' ', "\n", "\t"], ',', $s['domains.nameservers']))),
                static fn (string $ns): bool => $ns !== '',
            )));
        }
        if (isset($s['domains.delegation_hours'])) {
            $c->set('saas.domains.delegation_hours', (int) $s['domains.delegation_hours']);
        }
        $registrars = [];
        foreach (['a', 'b'] as $n) {
            $p = "domains.registrar_{$n}_";
            if (isset($s[$p.'name'])) {
                $registrars[] = ['name' => $s[$p.'name'], 'url' => $s[$p.'url'] ?? null, 'register_price' => $s[$p.'register_price'] ?? null,
                    'renew_price' => $s[$p.'renew_price'] ?? null, 'checked_on' => $s[$p.'checked_on'] ?? null];
            }
        }
        $c->set('saas.domains.registrars', $registrars);

        // Cache: lo stesso indirizzo vale per entrambe le connessioni Redis (generale e cache).
        foreach (['default', 'cache'] as $connection) {
            $set("database.redis.{$connection}.host", $s['cache.redis_host'] ?? null);
            if (isset($s['cache.redis_port'])) {
                $c->set("database.redis.{$connection}.port", (int) $s['cache.redis_port']);
            }
            $set("database.redis.{$connection}.password", $s['cache.redis_password'] ?? null);
        }
        $store = $s['cache.store'] ?? 'auto';
        if ($store !== 'auto') {
            $c->set('cache.default', $store);
        }

        return $this->fallbacks();
    }

    /** @return list<string> */
    private function fallbacks(): array
    {
        $c = $this->config;
        $warnings = [];

        if (in_array($c->get('cache.default'), ['redis', 'failover'], true)) {
            if (! self::redisAvailable($c->get('database.redis.client'), $c->get('database.redis.cache.host'))) {
                $c->set('cache.default', 'database');
                $warnings[] = 'Redis non disponibile: cache sul database.';
            } else {
                // Redis fermo o pieno non deve fermare accesso, cron e code: se non risponde si passa al database.
                $c->set('cache.default', 'failover');
            }
        }

        $disk = $c->get('filesystems.disks.backups');
        if (is_array($disk) && ($disk['driver'] ?? null) === 'sftp' && (! is_string($disk['host'] ?? null) || $disk['host'] === '')) {
            $c->set('filesystems.disks.backups', ['driver' => 'local', 'root' => storage_path('app/backups'), 'throw' => true]);
            $warnings[] = 'Spazio dei backup esterno non configurato: i dump restano sul server.';
        }

        if ($c->get('mail.default') === 'smtp' && ! (is_string($c->get('mail.mailers.smtp.host')) && $c->get('mail.mailers.smtp.host') !== '')) {
            $c->set('mail.default', 'log');
            $warnings[] = 'Posta non configurata: le email finiscono nel log.';
        }

        $remoteReady = is_string($c->get('saas.crypto.service_url')) && $c->get('saas.crypto.service_url') !== ''
            && is_string($c->get('saas.crypto.signing_key')) && $c->get('saas.crypto.signing_key') !== '';
        $c->set('saas.crypto.trial', false);
        if ($c->get('saas.crypto.vault') === 'remote' && ! $remoteReady) {
            $c->set('saas.crypto.vault', 'local');
            $c->set('saas.crypto.trial', true);
            $warnings[] = 'Servizio chiavi non configurato: chiave principale locale, solo per associazioni di prova.';
        } elseif ($c->get('saas.crypto.vault') !== 'remote' && $c->get('app.env') === 'production') {
            // In produzione la chiave locale (scelta a mano o per variabile assente) vale come «di prova».
            $c->set('saas.crypto.trial', true);
            $warnings[] = 'Chiave principale locale in produzione: piattaforma di prova, il portale non crea associazioni.';
        }

        $c->set('saas.platform_warnings', $warnings);

        return $warnings;
    }

    private static function redisAvailable(mixed $client, mixed $host): bool
    {
        if ($client === 'phpredis' && ! extension_loaded('redis')) {
            return false;
        }
        if (is_string($host) && str_starts_with($host, '/')) {
            return file_exists($host);
        }

        return is_string($host) && $host !== '';
    }
}
