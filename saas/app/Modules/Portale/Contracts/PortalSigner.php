<?php

declare(strict_types=1);

namespace App\Modules\Portale\Contracts;

/**
 * Chiamate firmate dal gestionale verso il portale, per i moduli che non sono il Portale (per esempio il ponte SDI della
 * fattura elettronica). La chiave del gestionale non esce mai da qui: i moduli ricevono solo il token già firmato.
 */
interface PortalSigner
{
    /** Indirizzo del portale (senza barra finale), per comporre le rotte delle sue API. */
    public function portalUrl(): string;

    /**
     * Token EdDSA con `typ` e le claim date, più iss (gestionale), aud (portale), iat, exp (+600 s) e jti usa e getta.
     * Le claim date non possono sovrascrivere queste.
     *
     * @param  array<string, mixed>  $claims
     */
    public function sign(string $typ, array $claims): string;
}
