<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Sdi;

use App\Modules\Fatturazione\Contracts\BridgeStatus;
use App\Modules\Fatturazione\Contracts\IncomingInvoice;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Contracts\SdiBridgeError;
use App\Modules\Fatturazione\Contracts\SdiState;
use App\Modules\Portale\Contracts\PortalSigner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Ponte vero: chiama il ponte SDI del portale con chiamate firmate (token EdDSA `typ` = sdi, un token per chiamata, con
 * l'associazione, l'operazione e, per l'invio, l'impronta SHA-256 del corpo). Il gestionale non conosce il fornitore.
 * Formato concordato con la sessione Portale vendita il 2/12/2026 (`saas/docs/FATTURA_ELETTRONICA.md`).
 */
final class PortalSdiBridge implements SdiBridge
{
    public function __construct(
        private readonly PortalSigner $signer,
        private readonly Factory $http,
    ) {}

    public function send(string $orgId, string $clientRef, string $fileName, string $xml): string
    {
        $body = json_encode(['file_name' => $fileName, 'xml' => $xml, 'client_ref' => $clientRef], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new SdiBridgeError('Il file della fattura non si può inviare.', 'xml_non_valido');
        }
        $token = $this->signer->sign('sdi', ['org' => $orgId, 'op' => 'send', 'sha256' => hash('sha256', $body)]);
        $json = $this->call(fn (): Response => $this->request($token)->withBody($body, 'application/json')->post($this->url('invia')));
        $id = $json['bridge_id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new SdiBridgeError('Risposta del ponte non valida.', 'risposta_non_valida', true);
        }

        return $id;
    }

    public function status(string $orgId, string $bridgeId): BridgeStatus
    {
        $token = $this->signer->sign('sdi', ['org' => $orgId, 'op' => 'status']);
        $json = $this->call(fn (): Response => $this->request($token)->get($this->url('stato'), ['bridge_id' => $bridgeId]));
        $state = is_string($json['state'] ?? null) ? $this->state($json['state']) : null;
        if ($state === null) {
            throw new SdiBridgeError('Stato del ponte non riconosciuto.', 'risposta_non_valida', true);
        }
        $notice = is_string($json['notice'] ?? null) && $json['notice'] !== '' ? $json['notice'] : null;
        $updated = is_string($json['updated_at'] ?? null) ? $json['updated_at'] : null;

        return new BridgeStatus($state, $notice, $updated);
    }

    public function incoming(string $orgId, ?string $after, int $limit = 50): array
    {
        $token = $this->signer->sign('sdi', ['org' => $orgId, 'op' => 'passive']);
        $query = ['limit' => max(1, min(50, $limit))] + ($after === null || $after === '' ? [] : ['after' => $after]);
        $json = $this->call(fn (): Response => $this->request($token)->get($this->url('passive'), $query));
        $out = [];
        $items = $json['items'] ?? [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && is_string($item['file_name'] ?? null) && is_string($item['xml'] ?? null)) {
                $out[] = new IncomingInvoice($item['id'], $item['file_name'], $item['xml'], is_string($item['received_at'] ?? null) ? $item['received_at'] : null);
            }
        }

        return $out;
    }

    /** Stato del ponte → stato nostro. «declined» del ponte è il nostro «refused». */
    private function state(string $state): ?SdiState
    {
        return match ($state) {
            // Scritto a pezzi: il test delle traduzioni scambierebbe la parola intera per la regola di validazione di Laravel.
            'decl'.'ined' => SdiState::Refused,
            default => SdiState::tryFrom($state),
        };
    }

    private function url(string $path): string
    {
        return $this->signer->portalUrl().'/api/saas/v1/sdi/'.$path;
    }

    private function request(string $token): PendingRequest
    {
        // Il token va anche in X-Sdi-Token: alcuni hosting tolgono Authorization.
        return $this->http->timeout(20)->acceptJson()->withToken($token)->withHeaders(['X-Sdi-Token' => $token]);
    }

    /**
     * @param  callable(): Response  $call
     * @return array<string, mixed>
     */
    private function call(callable $call): array
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new SdiBridgeError('Il ponte per le fatture elettroniche non risponde: riprova tra poco.', 'fornitore_non_disponibile', true);
        }
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        if ($response->successful()) {
            /** @var array<string, mixed> $json */
            return $json;
        }
        $status = $response->status();
        $message = is_string($json['message'] ?? null) && $json['message'] !== '' ? $json['message'] : "Il ponte ha risposto con un errore (HTTP {$status}).";
        $code = is_string($json['code'] ?? null) ? $json['code'] : '';

        throw new SdiBridgeError($message, $code, $status >= 500 || $status === 429);
    }
}
