<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * SMS con Twilio: Account SID, Auth Token e mittente (un numero Twilio o un nome alfanumerico). Dal TwilioSms del plugin.
 *
 * @phpstan-import-type SendResult from SmsGateway
 * @phpstan-import-type CheckResult from SmsGateway
 */
final class TwilioSms implements SmsGateway
{
    private const BASE = 'https://api.twilio.com';

    /** Errori di Twilio per cui riprovare è inutile (numero non valido, non raggiungibile, disiscritto…). */
    private const PERMANENT_CODES = [21211, 21214, 21408, 21610, 21612, 21614, 30003, 30004, 30005, 30006];

    /** @param  array<string, string>  $cfg */
    public function __construct(#[SensitiveParameter] private readonly array $cfg) {}

    public function id(): string
    {
        return 'twilio';
    }

    public function label(): string
    {
        return 'Twilio';
    }

    public static function fields(): array
    {
        return [
            'sms_twilio_sid' => 'Account SID di Twilio',
            'sms_twilio_token' => 'Auth Token di Twilio',
            'sms_twilio_from' => "Numero o mittente Twilio (facoltativo se c'è il mittente generale)",
        ];
    }

    public static function secretFields(): array
    {
        return ['sms_twilio_token'];
    }

    public function missing(): string
    {
        if (trim($this->cfg['sms_twilio_sid'] ?? '') === '' || trim($this->cfg['sms_twilio_token'] ?? '') === '') {
            return 'Inserisci Account SID e Auth Token di Twilio.';
        }

        return '';
    }

    private function sid(): string
    {
        return rawurlencode(trim($this->cfg['sms_twilio_sid'] ?? ''));
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth(trim($this->cfg['sms_twilio_sid'] ?? ''), trim($this->cfg['sms_twilio_token'] ?? ''))->acceptJson()->timeout(15);
    }

    public function send(string $to, string $text, string $sender): array
    {
        $from = trim($this->cfg['sms_twilio_from'] ?? '');
        if ($from === '') {
            $from = $sender;
        }
        if ($from === '') {
            return ['ok' => false, 'ref' => '', 'error' => 'Twilio: manca il numero o il mittente.', 'permanent' => true, 'parts' => 0];
        }
        try {
            $r = $this->client()->asForm()->post(self::BASE.'/2010-04-01/Accounts/'.$this->sid().'/Messages.json', ['To' => $to, 'From' => $from, 'Body' => $text]);
        } catch (ConnectionException) {
            return ['ok' => false, 'ref' => '', 'error' => 'Twilio non risponde: riprova più tardi.', 'permanent' => false, 'parts' => 0];
        }
        $data = $r->json();
        if ($r->successful() && is_array($data)) {
            $sid = $data['sid'] ?? '';
            $segments = $data['num_segments'] ?? 1;

            return ['ok' => true, 'ref' => is_scalar($sid) ? (string) $sid : '', 'error' => '', 'permanent' => false, 'parts' => max(1, is_numeric($segments) ? (int) $segments : 1)];
        }
        $errCode = is_array($data) && is_numeric($data['code'] ?? null) ? (int) $data['code'] : 0;
        $msg = is_array($data) && isset($data['message']) && is_scalar($data['message']) ? (string) $data['message'] : null;
        $permanent = in_array($errCode, self::PERMANENT_CODES, true) || in_array($r->status(), [401, 403], true);

        return ['ok' => false, 'ref' => '', 'error' => ProviderMessage::of('Twilio', $r->status(), $msg, [$this->cfg['sms_twilio_sid'] ?? '', $this->cfg['sms_twilio_token'] ?? '']), 'permanent' => $permanent, 'parts' => 0];
    }

    public function check(): array
    {
        try {
            $r = $this->client()->get(self::BASE.'/2010-04-01/Accounts/'.$this->sid().'/Balance.json');
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'Twilio non risponde: riprova più tardi.', 'credits' => null];
        }
        $data = $r->json();
        if ($r->status() === 200 && is_array($data)) {
            $balance = is_scalar($data['balance'] ?? null) ? (string) $data['balance'] : null;
            $currency = is_scalar($data['currency'] ?? null) ? (string) $data['currency'] : '';

            return ['ok' => true, 'message' => 'Twilio: connessione riuscita.', 'credits' => $balance === null ? null : trim($balance.' '.$currency)];
        }
        if (in_array($r->status(), [401, 403], true)) {
            return ['ok' => false, 'message' => 'Twilio: Account SID o Auth Token non validi.', 'credits' => null];
        }

        return ['ok' => false, 'message' => 'Twilio: risposta inattesa ('.$r->status().').', 'credits' => null];
    }
}
