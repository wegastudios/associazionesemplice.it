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
 * SumUp, pagina di pagamento ospitata («hosted checkout», dal SumUpApi del plugin): i dati della carta non passano da noi.
 * Si crea il pagamento con la chiave API e il codice commerciante, si manda il socio all'indirizzo di SumUp, poi si rilegge lo
 * stato: PAID = incassato. La chiave non compare mai negli errori né nei registri. Connessione al massimo 3 secondi, risposta 15.
 *
 * @phpstan-import-type Line from StripeGateway
 */
final readonly class SumUpGateway
{
    public const CONNECT_SECONDS = 3;

    private const BASE = 'https://api.sumup.com';

    public function __construct(private Http $http) {}

    /**
     * @param  list<Line>  $lines
     * @return array<string, mixed>
     */
    public static function checkoutPayload(array $lines, string $paymentId, string $merchantCode, string $returnUrl, string $brand, string $notifyUrl = ''): array
    {
        $total = 0;
        $names = [];
        foreach ($lines as $l) {
            $total += $l['amount_cents'];
            $names[] = $l['label'];
        }
        $description = mb_substr(trim($brand.' - '.implode(', ', $names), ' -'), 0, 200);

        $payload = [
            'checkout_reference' => $paymentId,
            'amount' => (float) (intdiv($total, 100).'.'.sprintf('%02d', $total % 100)),
            'currency' => 'EUR',
            'merchant_code' => $merchantCode,
            'description' => $description,
            'redirect_url' => $returnUrl,
            'hosted_checkout' => ['enabled' => true],
        ];
        if ($notifyUrl !== '') {
            $payload['return_url'] = $notifyUrl; // SumUp avvisa qui quando lo stato cambia; l'esito si rilegge sempre dal server
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id: string, url: string}
     */
    public function createCheckout(#[SensitiveParameter] string $key, array $payload): array
    {
        try {
            $res = $this->client($key)->post(self::BASE.'/v0.1/checkouts', $payload);
        } catch (ConnectionException) {
            throw self::unreachable();
        }
        $id = $res->json('id');
        $url = $res->json('hosted_checkout_url');
        if (! $res->successful() || ! is_string($id) || $id === '') {
            throw self::fail($res, $key);
        }
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new GatewayUnknown('SumUp non ha avviato il pagamento: riprova tra qualche minuto.');
        }

        return ['id' => $id, 'url' => $url];
    }

    /** @return array<string, mixed> */
    public function retrieveCheckout(#[SensitiveParameter] string $key, string $checkoutId): array
    {
        try {
            $res = $this->client($key)->get(self::BASE.'/v0.1/checkouts/'.rawurlencode($checkoutId));
        } catch (ConnectionException) {
            throw self::unreachable();
        }
        $data = $res->json();
        if (! $res->successful() || ! is_array($data)) {
            throw self::fail($res, $key);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** Prova della chiave: legge i dati del commerciante e controlla che il codice sia il suo. */
    public function test(#[SensitiveParameter] string $key, string $merchantCode): void
    {
        try {
            $res = $this->client($key)->get(self::BASE.'/v0.1/merchants/'.rawurlencode($merchantCode));
        } catch (ConnectionException) {
            throw self::unreachable();
        }
        if (! $res->successful()) {
            throw self::fail($res, $key);
        }
    }

    /** SumUp non risponde (rete, tempo scaduto): un messaggio nostro, mai l'eccezione (che potrebbe contenere l'indirizzo con la chiave). */
    private static function unreachable(): GatewayUnknown
    {
        return new GatewayUnknown('SumUp non risponde: riprova tra qualche minuto.');
    }

    /** @param  array<string, mixed>  $checkout */
    public static function isPaid(array $checkout): bool
    {
        return strtoupper(is_string($checkout['status'] ?? null) ? $checkout['status'] : '') === 'PAID';
    }

    /** @param  array<string, mixed>  $checkout */
    public static function isFailed(array $checkout): bool
    {
        return in_array(strtoupper(is_string($checkout['status'] ?? null) ? $checkout['status'] : ''), ['FAILED', 'EXPIRED'], true);
    }

    /**
     * Importo incassato in centesimi di euro; con una valuta diversa dall'euro vale 0 (il pagamento va controllato a mano).
     *
     * @param  array<string, mixed>  $checkout
     */
    public static function paidEurCents(array $checkout): int
    {
        if (isset($checkout['currency']) && strtoupper(is_string($checkout['currency']) ? $checkout['currency'] : '') !== 'EUR') {
            return 0;
        }
        $amount = $checkout['amount'] ?? 0;

        return max(0, (int) round((is_int($amount) || is_float($amount) || is_string($amount) ? (float) $amount : 0.0) * 100));
    }

    private function client(#[SensitiveParameter] string $key): PendingRequest
    {
        return $this->http->withToken($key)->acceptJson()->connectTimeout(self::CONNECT_SECONDS)->timeout(15);
    }

    private static function fail(Response $res, #[SensitiveParameter] string $key): RuntimeException
    {
        $status = $res->status();
        $msg = $res->json('message') ?? $res->json('error_message');
        $text = match (true) {
            $status === 401 || $status === 403 => 'SumUp: la chiave non è stata accettata.',
            $status === 429 => 'SumUp: troppe richieste, riprova più tardi.',
            default => 'SumUp: '.(is_string($msg) && $msg !== '' ? str_replace($key, '***', $msg) : 'risposta '.$status),
        };
        $text = mb_substr($text, 0, 160);

        return GatewayUnknown::applies($res) ? new GatewayUnknown($text) : new RuntimeException($text);
    }
}
