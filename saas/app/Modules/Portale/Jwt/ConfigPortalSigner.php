<?php

declare(strict_types=1);

namespace App\Modules\Portale\Jwt;

use App\Modules\Portale\Contracts\PortalSigner;
use App\Modules\Portale\PortalConfig;
use Illuminate\Support\Str;

/** Vedi PortalSigner: stessa firma dei consumi (UsageReport), con la chiave del gestionale dalla configurazione. */
final readonly class ConfigPortalSigner implements PortalSigner
{
    public const LIFETIME = 600;

    public function __construct(private PortalConfig $config) {}

    public function portalUrl(): string
    {
        return rtrim($this->config->portalUrl(), '/');
    }

    public function sign(string $typ, array $claims): string
    {
        $now = time();

        return EdDsaJwt::sign([
            'iss' => $this->config->saasUrl(),
            'aud' => $this->config->portalUrl(),
            'typ' => $typ,
            'iat' => $now,
            'exp' => $now + self::LIFETIME,
            'jti' => Str::uuid7()->toString(),
        ] + $claims, $this->config->signingSeed());
    }
}
