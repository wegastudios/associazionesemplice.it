<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

use InvalidArgumentException;
use SensitiveParameter;
use ZipArchive;

/** Lettura e controllo di certificati e chiavi per Apple Wallet e Google Wallet (dal plugin). */
final class WalletCredentials
{
    public static function supported(): bool
    {
        return class_exists(ZipArchive::class) && function_exists('openssl_pkcs7_sign') && function_exists('openssl_pkcs12_read');
    }

    /** Certificato in PEM; se arriva in binario (DER, come il .cer di Apple) lo converte. */
    public static function toPem(string $bytes, string $label = 'CERTIFICATE'): string
    {
        if (str_contains($bytes, '-----BEGIN')) {
            return str_replace("\r\n", "\n", trim($bytes))."\n";
        }

        // DER binario: mai trim(), toglierebbe un ultimo byte «bianco» e il certificato risulterebbe troncato.
        return '-----BEGIN '.$label."-----\n".chunk_split(base64_encode($bytes), 64, "\n").'-----END '.$label."-----\n";
    }

    /** @return array{cert: string, key: string} */
    public static function fromP12(string $bytes, #[SensitiveParameter] string $password): array
    {
        $out = [];
        if (! @openssl_pkcs12_read($bytes, $out, $password) || ! is_array($out) || ! is_string($out['cert'] ?? null) || ! is_string($out['pkey'] ?? null) || $out['cert'] === '' || $out['pkey'] === '') {
            throw new InvalidArgumentException('Impossibile leggere il file .p12: controlla la password. Se il file è stato esportato da «Accesso Portachiavi» con algoritmi vecchi, questo server non lo apre: carica invece il certificato e la chiave privata in formato PEM.');
        }

        $cert = $out['cert'];
        $pkey = $out['pkey'];

        return ['cert' => trim($cert)."\n", 'key' => trim($pkey)."\n"];
    }

    /**
     * Certificato (PEM o DER) e chiave privata (PEM, senza password) caricati a parte.
     *
     * @return array{cert: string, key: string}
     */
    public static function fromPem(string $cert, #[SensitiveParameter] string $key): array
    {
        $key = str_replace("\r\n", "\n", trim($key));
        if (! str_contains($key, '-----BEGIN') || ! str_contains($key, 'PRIVATE KEY-----')) {
            throw new InvalidArgumentException('Il file della chiave non è una chiave privata in formato PEM (la prima riga deve essere «BEGIN PRIVATE KEY» tra i trattini).');
        }

        return ['cert' => self::toPem($cert), 'key' => $key."\n"];
    }

    public static function checkPair(string $certPem, #[SensitiveParameter] string $keyPem): void
    {
        $cert = @openssl_x509_read($certPem);
        $key = @openssl_pkey_get_private($keyPem);
        if ($cert === false) {
            throw new InvalidArgumentException('Il certificato non è valido.');
        }
        if ($key === false) {
            throw new InvalidArgumentException('La chiave privata non è valida o è protetta da una password.');
        }
        if (! openssl_x509_check_private_key($cert, $key)) {
            throw new InvalidArgumentException('La chiave privata non corrisponde al certificato.');
        }
    }

    /** @return array{pass_type: string, team: string, expires: string} */
    public static function certInfo(string $certPem): array
    {
        $x = @openssl_x509_parse($certPem);
        if (! is_array($x)) {
            throw new InvalidArgumentException('Il certificato non è valido.');
        }
        $s = is_array($x['subject'] ?? null) ? $x['subject'] : [];
        $type = is_string($s['UID'] ?? null) ? $s['UID'] : '';
        $cn = is_string($s['CN'] ?? null) ? $s['CN'] : '';
        if ($type === '' && str_starts_with($cn, 'Pass Type ID: ')) {
            $type = substr($cn, strlen('Pass Type ID: '));
        }
        $to = $x['validTo_time_t'] ?? null;

        return ['pass_type' => $type, 'team' => is_string($s['OU'] ?? null) ? $s['OU'] : '', 'expires' => is_int($to) ? gmdate('Y-m-d', $to) : ''];
    }

    /** @return array{email: string, key: string} dal file JSON dell'account di servizio di Google Cloud */
    public static function googleFromJson(#[SensitiveParameter] string $json): array
    {
        $d = json_decode($json, true);
        if (! is_array($d) || ! is_string($d['client_email'] ?? null) || $d['client_email'] === '' || ! is_string($d['private_key'] ?? null) || $d['private_key'] === '') {
            throw new InvalidArgumentException('Il file non è la chiave JSON di un account di servizio Google (mancano «client_email» e «private_key»).');
        }
        if (@openssl_pkey_get_private($d['private_key']) === false) {
            throw new InvalidArgumentException('La chiave privata nel file JSON non è valida.');
        }

        return ['email' => $d['client_email'], 'key' => trim($d['private_key'])."\n"];
    }
}
