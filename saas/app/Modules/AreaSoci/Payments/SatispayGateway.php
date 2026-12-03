<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;
use SensitiveParameter;

/**
 * Satispay GBusiness (dal SatispayApi del plugin): pagamento su pagina di Satispay. Ogni richiesta si firma con la chiave
 * privata dell'associazione (HTTP Signature, regole in SatispayRules); l'esito si conferma con l'avviso di Satispay e,
 * comunque, rileggendo il pagamento dal server (l'avviso da solo non vale mai come prova).
 *
 * @phpstan-import-type Line from StripeGateway
 */
final readonly class SatispayGateway
{
    public function __construct(private Http $http) {}

    /**
     * Collega l'associazione a Satispay: crea la coppia di chiavi e registra quella pubblica con il codice di attivazione
     * (monouso). La chiave privata resta solo qui, cifrata.
     *
     * @return array{key_id: string, private_key: string}
     */
    public function connect(bool $live, #[SensitiveParameter] string $token): array
    {
        if (! function_exists('openssl_pkey_new')) {
            throw new RuntimeException('Satispay non può funzionare su questo server: manca l\'estensione «openssl» di PHP.');
        }
        $keys = self::generateKeys();
        try {
            $res = $this->client()->post(SatispayRules::base($live ? 'live' : 'sandbox').'/g_business/v1/authentication_keys', ['public_key' => $keys['public'], 'token' => $token]);
        } catch (ConnectionException) {
            throw new RuntimeException('Satispay non risponde: riprova tra qualche minuto.');
        }
        $keyId = self::parse($res)['key_id'] ?? null;
        if (! is_string($keyId) || $keyId === '') {
            throw new RuntimeException('Satispay non ha completato il collegamento: riprova.');
        }

        return ['key_id' => $keyId, 'private_key' => $keys['private']];
    }

    /** @return array{private: string, public: string} */
    public static function generateKeys(): array
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($res === false || ! openssl_pkey_export($res, $private)) {
            throw new RuntimeException('Satispay: non è stato possibile creare la chiave di firma.');
        }
        $details = openssl_pkey_get_details($res);

        if (! is_string($private)) {
            throw new RuntimeException('Satispay: non è stato possibile creare la chiave di firma.');
        }

        return ['private' => $private, 'public' => is_array($details) && is_string($details['key'] ?? null) ? $details['key'] : ''];
    }

    /**
     * Crea il pagamento: il socio va all'indirizzo restituito.
     *
     * @param  array<string, mixed>  $payload  vedi SatispayRules::paymentPayload
     * @return array{id: string, url: string}
     */
    public function createPayment(bool $live, string $keyId, #[SensitiveParameter] string $privateKey, array $payload, string $idempotencyKey): array
    {
        $d = $this->call($live, $keyId, $privateKey, 'POST', '/g_business/v1/payments', $payload, ['Idempotency-Key' => $idempotencyKey]);
        $id = is_string($d['id'] ?? null) ? SatispayRules::cleanId($d['id']) : '';
        $url = $d['redirect_url'] ?? null;
        if ($id === '' || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new RuntimeException('Satispay non ha avviato il pagamento: riprova tra qualche minuto.');
        }

        return ['id' => $id, 'url' => $url];
    }

    /** @return array<string, mixed> */
    public function retrievePayment(bool $live, string $keyId, #[SensitiveParameter] string $privateKey, string $paymentId): array
    {
        return $this->call($live, $keyId, $privateKey, 'GET', '/g_business/v1/payments/'.rawurlencode($paymentId));
    }

    /** Prova della firma: Satispay ha un punto apposta, che non muove denaro. */
    public function test(bool $live, string $keyId, #[SensitiveParameter] string $privateKey): void
    {
        $this->call($live, $keyId, $privateKey, 'POST', '/wally-services/protocol/tests/signature', ['ping' => 'associazione-semplice']);
    }

    /**
     * Intestazioni di una richiesta firmata.
     *
     * @return array<string, string>
     */
    public static function signedHeaders(bool $live, string $keyId, #[SensitiveParameter] string $privateKey, string $method, string $path, string $body, int $now): array
    {
        $base = SatispayRules::base($live ? 'live' : 'sandbox');
        $date = SatispayRules::httpDate($now);
        $digest = SatispayRules::digest($body);
        $string = SatispayRules::signingString($method, $path, SatispayRules::host($base), $date, $digest);
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false || ! openssl_sign($string, $signature, $key, OPENSSL_ALGO_SHA256) || ! is_string($signature)) {
            throw new RuntimeException('Satispay: la chiave di firma non è valida. Ricollega Satispay.');
        }

        return ['Date' => $date, 'Digest' => $digest, 'Authorization' => SatispayRules::authorization($keyId, base64_encode($signature))];
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $extra
     * @return array<string, mixed>
     */
    private function call(bool $live, string $keyId, #[SensitiveParameter] string $privateKey, string $method, string $path, ?array $json = null, array $extra = []): array
    {
        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $req = $this->client()->withHeaders([...self::signedHeaders($live, $keyId, $privateKey, $method, $path, $body, time()), ...$extra]);
        $url = SatispayRules::base($live ? 'live' : 'sandbox').$path;
        try {
            $res = $json === null ? $req->send($method, $url) : $req->withBody($body, 'application/json')->send($method, $url);
        } catch (ConnectionException) {
            // Esito incerto: la richiesta può essere arrivata (per i pagamenti vale la chiave di idempotenza).
            throw new GatewayUnknown('Satispay non risponde: riprova tra qualche minuto.');
        }

        return self::parse($res);
    }

    private function client(): PendingRequest
    {
        return $this->http->acceptJson()->connectTimeout(3)->timeout(15);
    }

    /** @return array<string, mixed> */
    private static function parse(Response $res): array
    {
        $data = $res->json();
        if (! $res->successful() || ! is_array($data)) {
            // Il testo di Satispay non si riporta così com'è: stati noti tradotti, il resto tagliato (mai più di 160 caratteri).
            $msg = match (true) {
                in_array($res->status(), [401, 403], true) => 'la chiave di firma non è più valida, ricollega Satispay',
                $res->status() === 429 => 'troppe richieste, riprova tra qualche minuto',
                is_array($data) && is_string($data['message'] ?? null) => mb_substr($data['message'], 0, 160),
                default => 'risposta '.$res->status(),
            };
            $text = 'Satispay: '.$msg;

            throw GatewayUnknown::applies($res) ? new GatewayUnknown($text) : new RuntimeException($text);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
