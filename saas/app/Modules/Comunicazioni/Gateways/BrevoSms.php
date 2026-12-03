<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * SMS transazionali con Brevo (ex Sendinblue): chiave API v3 e mittente alfanumerico. Dal BrevoSms del plugin.
 *
 * @phpstan-import-type SendResult from SmsGateway
 * @phpstan-import-type CheckResult from SmsGateway
 */
final class BrevoSms implements SmsGateway
{
    private const BASE = 'https://api.brevo.com';

    /** @param  array<string, string>  $cfg */
    public function __construct(#[SensitiveParameter] private readonly array $cfg) {}

    public function id(): string
    {
        return 'brevo';
    }

    public function label(): string
    {
        return 'Brevo';
    }

    public static function fields(): array
    {
        return ['sms_brevo_key' => 'Chiave API di Brevo (v3)'];
    }

    public static function secretFields(): array
    {
        return ['sms_brevo_key'];
    }

    public function missing(): string
    {
        return trim($this->cfg['sms_brevo_key'] ?? '') === '' ? 'Inserisci la chiave API di Brevo.' : '';
    }

    private function client(): PendingRequest
    {
        return Http::withHeaders(['api-key' => trim($this->cfg['sms_brevo_key'] ?? '')])->acceptJson()->timeout(15);
    }

    public function send(string $to, string $text, string $sender): array
    {
        try {
            $r = $this->client()->asJson()->post(self::BASE.'/v3/transactionalSMS/sms', [
                'sender' => $sender !== '' ? $sender : 'Info', 'recipient' => ltrim($to, '+'), 'content' => $text, 'type' => 'transactional',
            ]);
        } catch (ConnectionException) {
            return ['ok' => false, 'ref' => '', 'error' => 'Brevo non risponde: riprova più tardi.', 'permanent' => false, 'parts' => 0];
        }
        $data = $r->json();
        if ($r->successful() && is_array($data)) {
            $ref = $data['messageId'] ?? $data['reference'] ?? '';
            $count = $data['smsCount'] ?? 1;

            return ['ok' => true, 'ref' => is_scalar($ref) ? (string) $ref : '', 'error' => '', 'permanent' => false, 'parts' => max(1, is_numeric($count) ? (int) $count : 1)];
        }
        $msg = is_array($data) && isset($data['message']) && is_scalar($data['message']) ? (string) $data['message'] : null;

        return ['ok' => false, 'ref' => '', 'error' => ProviderMessage::of('Brevo', $r->status(), $msg, [$this->cfg['sms_brevo_key'] ?? '']), 'permanent' => in_array($r->status(), [400, 401, 402, 403], true), 'parts' => 0];
    }

    public function check(): array
    {
        try {
            $r = $this->client()->get(self::BASE.'/v3/account');
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'Brevo non risponde: riprova più tardi.', 'credits' => null];
        }
        $data = $r->json();
        if ($r->status() === 200 && is_array($data)) {
            $credits = null;
            $plans = is_array($data['plan'] ?? null) ? $data['plan'] : [];
            foreach ($plans as $plan) {
                if (is_array($plan) && strtolower(is_scalar($plan['type'] ?? null) ? (string) $plan['type'] : '') === 'sms' && is_numeric($plan['credits'] ?? null)) {
                    $credits = (string) ((float) ($credits ?? 0) + (float) $plan['credits']);
                }
            }

            return ['ok' => true, 'message' => 'Brevo: connessione riuscita.', 'credits' => $credits];
        }
        if (in_array($r->status(), [401, 403], true)) {
            return ['ok' => false, 'message' => 'Brevo: la chiave API non è valida.', 'credits' => null];
        }

        return ['ok' => false, 'message' => 'Brevo non ha risposto come previsto (codice '.$r->status().'): riprova più tardi.', 'credits' => null];
    }
}
