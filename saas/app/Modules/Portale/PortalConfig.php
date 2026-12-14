<?php

declare(strict_types=1);

namespace App\Modules\Portale;

use App\Modules\Portale\Jwt\EdDsaJwt;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/** Indirizzi, chiavi pubbliche fissate del portale e chiave di firma del SaaS (config/saas.php, sezione portal). */
final readonly class PortalConfig
{
    public const AUDIENCE = 'associazionesemplice-saas';

    public function __construct(private Repository $config) {}

    /** Indirizzo del portale, che è anche l'emittente dei suoi token. */
    public function portalUrl(): string
    {
        return rtrim($this->string('saas.portal.url'), '/');
    }

    /** Emittente dei token del SaaS e destinatario di quelli del portale. */
    public function saasUrl(): string
    {
        return rtrim($this->string('app.url'), '/');
    }

    /** @return array<string, string> kid => chiave pubblica base64url */
    public function portalKeys(): array
    {
        $keys = [];
        $configured = $this->config->get('saas.portal.public_keys', '');
        foreach (explode(',', is_string($configured) ? $configured : '') as $pair) {
            [$kid, $x] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($kid !== '' && strlen(EdDsaJwt::unb64($x)) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                $keys[$kid] = $x;
            }
        }

        return $keys;
    }

    /** Seme (32 byte) della chiave con cui il SaaS firma verso il portale. */
    public function signingSeed(): string
    {
        $seed = base64_decode($this->string('saas.portal.signing_key'), true);

        return $seed !== false && strlen($seed) === SODIUM_CRYPTO_SIGN_SEEDBYTES
            ? $seed
            : throw new RuntimeException('SAAS_PORTAL_SIGNING_KEY non valida.');
    }

    /**
     * Chiave pubblica con cui il SaaS riconosce i propri token interni (rotta del PHP web): quella della sua stessa
     * chiave di firma, `kid` con prefisso `saas-`. Senza chiave di firma valida nessuno è ammesso.
     *
     * @return array<string, string> kid => chiave pubblica base64url
     */
    public function runtimeKeys(): array
    {
        try {
            $seed = $this->signingSeed();
        } catch (RuntimeException) {
            return [];
        }
        if ($seed === '') {
            return [];
        }
        $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));

        return [EdDsaJwt::kid($public, 'saas-') => EdDsaJwt::b64($public)];
    }

    /** @return list<string> i nameserver a cui il cliente delega il dominio personalizzato */
    public function nameservers(): array
    {
        $list = $this->config->get('saas.domains.nameservers', []);
        $out = [];
        foreach (is_array($list) ? $list : [] as $ns) {
            if (is_string($ns) && $ns !== '') {
                $out[] = rtrim(strtolower($ns), '.');
            }
        }

        return $out;
    }

    /** Il nome verso cui puntare un CNAME, oppure null se il collegamento con CNAME è spento. */
    public function cnameTarget(): ?string
    {
        if ($this->config->get('saas.domains.cname') !== true) {
            return null;
        }
        $target = $this->config->get('saas.domains.cname_target');
        $target = is_string($target) ? rtrim(strtolower(trim($target)), '.') : '';

        return $target !== '' ? $target : null;
    }

    /**
     * I registrar da proporre al cliente, solo con la funzione accesa e solo quelli completi: nome, link https, prezzo di
     * rinnovo e data del controllo (decisione dell'11/12/2026: il rinnovo si mostra sempre).
     *
     * @return list<array{name: string, url: string, register_cents: int|null, renew_cents: int, checked_on: string}>
     */
    public function registrars(): array
    {
        if ($this->config->get('saas.domains.registrars_enabled') !== true) {
            return [];
        }
        $cents = static function (mixed $v): ?int {
            return is_string($v) && preg_match('/^(\d{1,4})(?:[.,](\d{1,2}))?$/', trim($v), $m) === 1
                ? (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0') : null;
        };
        $out = [];
        $list = $this->config->get('saas.domains.registrars', []);
        foreach (is_array($list) ? $list : [] as $r) {
            $name = is_array($r) && is_string($r['name'] ?? null) ? trim($r['name']) : '';
            $url = is_array($r) && is_string($r['url'] ?? null) ? trim($r['url']) : '';
            $renew = is_array($r) ? $cents($r['renew_price'] ?? null) : null;
            $checked = is_array($r) && is_string($r['checked_on'] ?? null) ? trim($r['checked_on']) : '';
            if ($name === '' || ! str_starts_with($url, 'https://') || $renew === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $checked) !== 1) {
                continue;
            }
            $out[] = ['name' => $name, 'url' => $url, 'register_cents' => $cents($r['register_price'] ?? null), 'renew_cents' => $renew, 'checked_on' => $checked];
        }

        return $out;
    }

    public function delegationHours(): int
    {
        $hours = $this->config->get('saas.domains.delegation_hours', 72);

        return is_int($hours) && $hours > 0 ? $hours : 72;
    }

    public function retentionDays(): int
    {
        $days = $this->config->get('saas.portal.retention_days', 366);

        return is_int($days) && $days > 0 ? $days : 366;
    }

    public function trialPurgeDays(): int
    {
        $days = $this->config->get('saas.portal.trial_purge_days', 7);

        return is_int($days) && $days > 0 ? $days : 7;
    }

    public function purgeEnabled(): bool
    {
        return $this->config->get('saas.portal.purge_enabled', false) === true;
    }

    public function purgeMaxPerNight(): int
    {
        $max = $this->config->get('saas.portal.purge_max_per_night', 5);

        return is_int($max) && $max > 0 ? $max : 5;
    }

    public function graceDays(): int
    {
        $days = $this->config->get('saas.portal.grace_days', 0);

        return is_int($days) && $days >= 0 ? $days : 0;
    }

    private function string(string $key): string
    {
        $value = $this->config->get($key);

        return is_string($value) && $value !== '' ? $value : throw new RuntimeException("Configurazione mancante: {$key}");
    }
}
