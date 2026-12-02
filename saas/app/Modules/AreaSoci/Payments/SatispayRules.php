<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Payments;

/**
 * Satispay (GBusiness API): regole pure, senza rete. Dal SatispayRules del plugin. Le richieste si firmano con una
 * chiave RSA («HTTP Signature»): si firma una stringa fatta di metodo e percorso, host, data e impronta SHA-256 del corpo.
 *
 * @phpstan-import-type Line from StripeGateway
 */
final class SatispayRules
{
    public const ID = 'satispay';

    public const BASE_LIVE = 'https://authservices.satispay.com';

    public const BASE_SANDBOX = 'https://staging.authservices.satispay.com';

    public static function base(string $mode): string
    {
        return $mode === 'live' ? self::BASE_LIVE : self::BASE_SANDBOX;
    }

    public static function host(string $base): string
    {
        return (string) parse_url($base, PHP_URL_HOST);
    }

    /** Intestazione Digest: impronta SHA-256 del corpo (anche vuoto). */
    public static function digest(string $body): string
    {
        return 'SHA-256='.base64_encode(hash('sha256', $body, true));
    }

    /** Data della richiesta nel formato delle intestazioni HTTP. */
    public static function httpDate(int $timestamp): string
    {
        return gmdate('D, d M Y H:i:s', $timestamp).' GMT';
    }

    /** Stringa che si firma. */
    public static function signingString(string $method, string $path, string $host, string $date, string $digest): string
    {
        return '(request-target): '.strtolower($method).' '.$path."\n"
            .'host: '.$host."\n"
            .'date: '.$date."\n"
            .'digest: '.$digest;
    }

    /** Intestazione Authorization con la firma già calcolata (base64). */
    public static function authorization(string $keyId, string $signatureB64): string
    {
        return 'Signature keyId="'.$keyId.'", algorithm="rsa-sha256", headers="(request-target) host date digest", signature="'.$signatureB64.'"';
    }

    /** Indirizzo a cui Satispay avvisa dell'esito: {uuid} è sostituito da Satispay con l'identificativo del pagamento. */
    public static function callbackUrl(string $base): string
    {
        return $base.(! str_contains($base, '?') ? '?' : '&').'payment_id={uuid}';
    }

    /**
     * Corpo JSON per creare il pagamento (importo in centesimi di euro).
     *
     * @param  list<Line>  $lines
     * @return array<string, mixed>
     */
    public static function paymentPayload(array $lines, string $publicId, string $callbackUrl, string $redirectUrl, string $brand): array
    {
        $total = 0;
        $labels = [];
        foreach ($lines as $l) {
            $total += $l['amount_cents'];
            $labels[] = $l['label'];
        }
        $summary = trim(($brand !== '' ? $brand.': ' : '').implode(', ', $labels));

        return [
            'flow' => 'MATCH_CODE',
            'amount_unit' => $total,
            'currency' => 'EUR',
            'external_code' => $publicId,
            'callback_url' => $callbackUrl,
            'redirect_url' => $redirectUrl,
            'description' => mb_substr($summary, 0, 255),
            'metadata' => ['payment' => $publicId],
        ];
    }

    /** @param  array<string, mixed>  $payment */
    public static function isAccepted(array $payment): bool
    {
        return strtoupper(self::text($payment, 'status')) === 'ACCEPTED';
    }

    /** @param  array<string, mixed>  $payment */
    public static function isFailed(array $payment): bool
    {
        return in_array(strtoupper(self::text($payment, 'status')), ['CANCELED', 'CANCELLED', 'EXPIRED'], true);
    }

    /**
     * Importo incassato in centesimi di euro; con una valuta diversa dall'euro vale 0 (il pagamento va controllato a mano).
     *
     * @param  array<string, mixed>  $payment
     */
    public static function paidEurCents(array $payment): int
    {
        if (isset($payment['currency']) && strtoupper(self::text($payment, 'currency')) !== 'EUR') {
            return 0;
        }
        $amount = $payment['amount_unit'] ?? 0;

        return is_numeric($amount) ? max(0, (int) $amount) : 0;
    }

    /**
     * Controllo della configurazione: satispay_mode, satispay_key_id, satispay_private_key, site_https (facoltativo).
     *
     * @param  array<string, mixed>  $c
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public static function validate(array $c): array
    {
        $errors = [];
        $warnings = [];
        $https = ! array_key_exists('site_https', $c) || ! empty($c['site_https']);
        $mode = self::text($c, 'satispay_mode') === 'live' ? 'live' : 'sandbox';
        if (trim(self::text($c, 'satispay_key_id')) === '' || trim(self::text($c, 'satispay_private_key')) === '') {
            $errors[] = 'Satispay non è ancora collegato. Inserisci il codice di attivazione che trovi nell\'area Satispay Business e premi «Collega Satispay».';
        }
        if (! $https) {
            $msg = 'Satispay funziona solo se l\'indirizzo inizia con https: serve per la conferma automatica dei pagamenti.';
            if ($mode === 'live') {
                $errors[] = $msg;
            } else {
                $warnings[] = $msg;
            }
        }
        if ($mode === 'live' && $errors === []) {
            $warnings[] = 'Satispay è in modalità reale: i pagamenti sono veri.';
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /** Identificativo scelto da Satispay per un pagamento: solo lettere, cifre e trattini (viene usato in un indirizzo). */
    public static function cleanId(string $id): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_\-]/', '', $id);
    }

    /** @param  array<string, mixed>  $a */
    private static function text(array $a, string $key): string
    {
        $v = $a[$key] ?? '';

        return is_scalar($v) ? (string) $v : '';
    }
}
