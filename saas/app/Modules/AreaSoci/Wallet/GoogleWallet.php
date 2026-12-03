<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Tessera per Google Wallet (dal plugin): indirizzo «Salva su Google Wallet» con la tessera in un JWT firmato (RS256) con la chiave
 * dell'account di servizio dell'associazione. Nessuna chiamata a Google dal nostro server.
 *
 * @phpstan-import-type Card from ApplePass
 */
final class GoogleWallet
{
    /** Limite di Google per il JWT contenuto in un indirizzo. */
    public const MAX_JWT = 1800;

    public static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** @return array{defaultValue: array{language: string, value: string}} */
    private static function text(string $v): array
    {
        return ['defaultValue' => ['language' => 'it', 'value' => $v]];
    }

    /**
     * @param  array{issuer: string, email: string, key: string}  $cfg
     * @param  Card  $card
     */
    public static function saveUrl(#[SensitiveParameter] array $cfg, array $card, string $origin, int $now): string
    {
        $issuer = (string) preg_replace('/[^0-9]/', '', $cfg['issuer']);
        if ($issuer === '') {
            throw new InvalidArgumentException('ID emittente di Google Wallet non valido.');
        }
        $classId = $issuer.'.asem_card';
        $rgb = Png::rgb($card['color']);
        $obj = [
            'id' => $issuer.'.asem_p'.preg_replace('/[^A-Za-z0-9_-]/', '', $card['id']),
            'classId' => $classId,
            'state' => 'ACTIVE',
            'hexBackgroundColor' => sprintf('#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2]),
            'cardTitle' => self::text($card['org'] !== '' ? $card['org'] : 'Tessera'),
            'header' => self::text($card['name']),
            'subheader' => self::text($card['type']),
            'textModulesData' => [
                ['id' => 'card', 'header' => 'Tessera n.', 'body' => $card['card_number']],
                ['id' => 'valid', 'header' => 'Valida fino al', 'body' => $card['until_text']],
            ],
        ];
        if ($card['url'] !== '') {
            $obj['barcode'] = ['type' => 'QR_CODE', 'value' => $card['url'], 'alternateText' => ''];
        }
        $last = '';
        // Se il JWT supera il limite si tolgono i dettagli facoltativi, uno alla volta.
        foreach ([[], ['subheader'], ['subheader', 'textModulesData']] as $drop) {
            $o = $obj;
            foreach ($drop as $k) {
                unset($o[$k]);
            }
            $last = self::jwt($cfg['key'], [
                'iss' => $cfg['email'], 'aud' => 'google', 'typ' => 'savetowallet', 'iat' => $now, 'origins' => [$origin],
                'payload' => ['genericClasses' => [['id' => $classId]], 'genericObjects' => [$o]],
            ]);
            if (strlen($last) <= self::MAX_JWT) {
                return 'https://pay.google.com/gp/v/save/'.$last;
            }
        }
        throw new InvalidArgumentException('La tessera è troppo lunga per Google Wallet.');
    }

    /** @param  array<string, mixed>  $claims */
    public static function jwt(#[SensitiveParameter] string $keyPem, array $claims): string
    {
        $key = @openssl_pkey_get_private($keyPem);
        if ($key === false) {
            throw new InvalidArgumentException('Chiave di Google Wallet non valida: ricarica il file JSON dell\'account di servizio.');
        }
        $input = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)).'.'
            .self::b64url(json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $sig = '';
        if (! openssl_sign($input, $sig, $key, OPENSSL_ALGO_SHA256) || ! is_string($sig)) {
            throw new InvalidArgumentException('Firma per Google Wallet non riuscita.');
        }

        return $input.'.'.self::b64url($sig);
    }
}
