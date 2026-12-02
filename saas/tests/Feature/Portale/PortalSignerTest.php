<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\PortalSigner;

require_once __DIR__.'/PortalHelpers.php';

/*
 * Firma delle chiamate al portale per gli altri moduli (ponte SDI della fattura elettronica): typ e claim del modulo,
 * più iss, aud, iat, exp e jti che il modulo non può cambiare.
 */

/** @return array<string, mixed> */
function signerPayload(string $token): array
{
    $parts = explode('.', $token);
    $json = base64_decode(strtr($parts[1] ?? '', '-_', '+/'), true);

    return is_string($json) ? (array) json_decode($json, true) : [];
}

it('firma con typ e claim del modulo, e tiene iss, aud, scadenza e jti propri', function (): void {
    fakePortal();
    $signer = app(PortalSigner::class);

    $first = signerPayload($signer->sign('sdi', ['org' => 'abc', 'op' => 'send', 'exp' => 1, 'aud' => 'https://altrove.example']));
    $second = signerPayload($signer->sign('sdi', ['org' => 'abc']));

    expect($first['typ'])->toBe('sdi')
        ->and($first['org'])->toBe('abc')
        ->and($first['op'])->toBe('send')
        ->and($first['aud'])->toBe(config('saas.portal.url'))
        ->and(is_int($first['exp']) && is_int($first['iat']) ? $first['exp'] - $first['iat'] : null)->toBe(600)
        ->and($first['jti'])->not->toBe($second['jti'])
        ->and($signer->portalUrl())->not->toEndWith('/');
});
