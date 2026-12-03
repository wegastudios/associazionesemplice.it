<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Push;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;
use SensitiveParameter;

/**
 * Notifiche Web Push senza librerie esterne (dal WebPush del plugin): cifratura del messaggio (RFC 8291, aes128gcm / RFC 8188)
 * e firma VAPID (RFC 8292, ES256). Serve openssl (curva P-256, ECDH, AES-GCM). Solo calcoli: l'invio è di MemberPush.
 */
final class WebPushCrypto
{
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    private const PRIV_PREFIX = '30770201010420';

    private const PRIV_MIDDLE = 'a00a06082a8648ce3d030107a144034200';

    /** Servizi di push riconosciuti: l'indirizzo di una sottoscrizione deve stare qui (evita richieste verso indirizzi arbitrari). */
    public const HOST_SUFFIXES = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'];

    /** Windows (WNS) ha un sottodominio diverso per ogni regione: solo i sottodomini. */
    public const SUBDOMAIN_ONLY = ['notify.windows.com'];

    public static function supported(): bool
    {
        return function_exists('openssl_pkey_derive') && function_exists('openssl_pkey_new') && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }

    public static function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function unb64u(string $s): string
    {
        $raw = base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);

        return $raw === false ? '' : $raw;
    }

    /** L'indirizzo è https e di un servizio di push noto? */
    public static function allowedEndpoint(string $url): bool
    {
        $p = parse_url($url);
        if (! is_array($p) || ($p['scheme'] ?? '') !== 'https' || ! isset($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        $host = strtolower($p['host']);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || strlen($url) > 600) {
            return false;
        }
        if (isset($p['port']) && $p['port'] !== 443) {
            return false;
        }
        if (in_array($host, self::HOST_SUFFIXES, true)) {
            return true;
        }
        foreach (self::SUBDOMAIN_ONLY as $s) {
            if (str_ends_with($host, '.'.$s)) {
                return true;
            }
        }

        return false;
    }

    // ---------- Chiavi ----------

    /** Punto pubblico non compresso (65 byte) di una chiave EC. */
    public static function publicRaw(OpenSSLAsymmetricKey $pkey): string
    {
        $d = openssl_pkey_get_details($pkey);
        $ec = is_array($d) && is_array($d['ec'] ?? null) ? $d['ec'] : [];
        $x = is_string($ec['x'] ?? null) ? $ec['x'] : '';
        $y = is_string($ec['y'] ?? null) ? $ec['y'] : '';

        return "\x04".str_pad($x, 32, "\0", STR_PAD_LEFT).str_pad($y, 32, "\0", STR_PAD_LEFT);
    }

    /** @return array{pem: string, public: string} nuova coppia P-256 */
    public static function newKeypair(): array
    {
        $res = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($res === false) {
            throw new RuntimeException('Impossibile creare le chiavi (openssl).');
        }
        $pem = '';
        openssl_pkey_export($res, $pem);

        if (! is_string($pem) || $pem === '') {
            throw new RuntimeException('Impossibile esportare le chiavi (openssl).');
        }

        return ['pem' => $pem, 'public' => self::publicRaw($res)];
    }

    private static function pem(string $label, string $der): string
    {
        return '-----BEGIN '.$label."-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END '.$label."-----\n";
    }

    public static function publicPem(string $public65): string
    {
        return self::pem('PUBLIC KEY', (string) hex2bin(self::SPKI_PREFIX).$public65);
    }

    /** Chiave privata da valore grezzo (32 byte) e punto pubblico (65 byte). */
    public static function privatePem(string $d32, string $public65): string
    {
        return self::pem('EC PRIVATE KEY', (string) hex2bin(self::PRIV_PREFIX).$d32.(string) hex2bin(self::PRIV_MIDDLE).$public65);
    }

    // ---------- Cifratura (RFC 8291) ----------

    private static function hmac(string $key, string $data): string
    {
        return hash_hmac('sha256', $data, $key, true);
    }

    private static function expand(string $prk, string $info, int $len): string
    {
        return substr(self::hmac($prk, $info."\x01"), 0, $len);
    }

    /**
     * Tutti i passaggi della cifratura (utile ai test con i valori dell'RFC).
     *
     * @param  array{pem: string, public: string}|null  $eph  chiave temporanea del mittente (se manca ne crea una)
     * @param  string|null  $salt  16 byte (se manca, casuale)
     * @return array{ecdh: string, prk_key: string, key_info: string, ikm: string, cek: string, nonce: string, header: string, ciphertext: string, body: string}
     */
    public static function parts(string $payload, string $uaPublic, #[SensitiveParameter] string $auth, ?array $eph = null, ?string $salt = null): array
    {
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($auth) < 16) {
            throw new InvalidArgumentException('Chiavi della sottoscrizione non valide.');
        }
        $eph ??= self::newKeypair();
        $salt ??= random_bytes(16);
        $peer = openssl_pkey_get_public(self::publicPem($uaPublic));
        $mine = openssl_pkey_get_private($eph['pem']);
        $ecdh = $peer !== false && $mine !== false ? openssl_pkey_derive($peer, $mine, 32) : false;
        if ($ecdh === false) {
            throw new RuntimeException('Calcolo della chiave condivisa non riuscito.');
        }
        $prkKey = self::hmac($auth, $ecdh);
        $keyInfo = "WebPush: info\0".$uaPublic.$eph['public'];
        $ikm = self::expand($prkKey, $keyInfo, 32);
        $prk = self::hmac($salt, $ikm);
        $cek = self::expand($prk, "Content-Encoding: aes128gcm\0", 16);
        $nonce = self::expand($prk, "Content-Encoding: nonce\0", 12);
        $header = $salt.pack('N', 4096).chr(65).$eph['public'];
        $tag = '';
        $cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('Cifratura non riuscita.');
        }
        $ct = $cipher.$tag;

        return ['ecdh' => $ecdh, 'prk_key' => $prkKey, 'key_info' => $keyInfo, 'ikm' => $ikm, 'cek' => $cek, 'nonce' => $nonce, 'header' => $header, 'ciphertext' => $ct, 'body' => $header.$ct];
    }

    public static function encrypt(string $payload, string $uaPublic, #[SensitiveParameter] string $auth): string
    {
        return self::parts($payload, $uaPublic, $auth)['body'];
    }

    // ---------- VAPID (RFC 8292) ----------

    /** Firma ECDSA da DER a R||S (64 byte). */
    public static function derToRaw(string $der): string
    {
        $o = 2;
        $out = '';
        if (($der[0] ?? '') !== "\x30") {
            return '';
        }
        if ((ord($der[1]) & 0x80) !== 0) {
            $o += ord($der[1]) & 0x7F;
        }
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$o + 1]);
            $int = ltrim(substr($der, $o + 2, $len), "\0");
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $o += 2 + $len;
        }

        return $out;
    }

    /** Firma ECDSA da R||S a DER (per verificare con openssl). */
    public static function rawToDer(string $raw): string
    {
        $enc = static function (string $i): string {
            $i = ltrim($i, "\0");
            if ($i === '' || (ord($i[0]) & 0x80) !== 0) {
                $i = "\0".$i;
            }

            return "\x02".chr(strlen($i)).$i;
        };
        $body = $enc(substr($raw, 0, 32)).$enc(substr($raw, 32, 32));

        return "\x30".chr(strlen($body)).$body;
    }

    public static function jwt(string $audience, string $subject, #[SensitiveParameter] string $privatePem, ?int $exp = null): string
    {
        $h = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_THROW_ON_ERROR));
        $c = self::b64u(json_encode(['aud' => $audience, 'exp' => $exp ?? time() + 12 * 3600, 'sub' => $subject], JSON_THROW_ON_ERROR));
        $der = '';
        if (! openssl_sign($h.'.'.$c, $der, $privatePem, OPENSSL_ALGO_SHA256) || ! is_string($der)) {
            throw new RuntimeException('Firma VAPID non riuscita.');
        }

        return $h.'.'.$c.'.'.self::b64u(self::derToRaw($der));
    }
}
