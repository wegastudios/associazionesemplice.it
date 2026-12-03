<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;

/**
 * Newsletter con Brevo: contatti e liste (chiave API v3). Dal BrevoNewsletter del plugin.
 *
 * @phpstan-import-type Contact from NewsletterGateway
 */
final class BrevoNewsletter implements NewsletterGateway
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
        return ['newsletter_brevo_key' => 'Chiave API di Brevo (v3)'];
    }

    public static function secretFields(): array
    {
        return ['newsletter_brevo_key'];
    }

    public function missing(): string
    {
        return trim($this->cfg['newsletter_brevo_key'] ?? '') === '' ? 'Inserisci la chiave API di Brevo.' : '';
    }

    private function client(): PendingRequest
    {
        return Http::withHeaders(['api-key' => trim($this->cfg['newsletter_brevo_key'] ?? '')])->acceptJson()->timeout(20);
    }

    /** @param  array<string, mixed>|null  $json */
    private function call(string $method, string $path, ?array $json = null): Response
    {
        try {
            $client = $this->client();
            if ($json !== null) {
                $client = $client->asJson();
            }

            return $client->send($method, self::BASE.$path, $json !== null ? ['json' => $json] : []);
        } catch (ConnectionException) {
            throw new RuntimeException('Brevo non risponde: riprova più tardi.');
        }
    }

    private function fail(Response $r): RuntimeException
    {
        $data = $r->json();
        $msg = is_array($data) && isset($data['message']) && is_scalar($data['message']) ? (string) $data['message'] : null;

        return new RuntimeException(ProviderMessage::of('Brevo', $r->status(), $msg, [$this->cfg['newsletter_brevo_key'] ?? '']));
    }

    /** @return array<int|string, string> */
    public function lists(): array
    {
        $r = $this->call('GET', '/v3/contacts/lists?limit=50&offset=0');
        $data = $r->json();
        if ($r->status() !== 200 || ! is_array($data)) {
            throw $this->fail($r);
        }
        $out = [];
        $lists = is_array($data['lists'] ?? null) ? $data['lists'] : [];
        foreach ($lists as $l) {
            if (is_array($l) && isset($l['id']) && is_scalar($l['id'])) {
                $out[(string) $l['id']] = is_scalar($l['name'] ?? null) ? (string) $l['name'] : (string) $l['id'];
            }
        }

        return $out;
    }

    public function subscribe(array $contact, string $list, bool $extra): void
    {
        $attrs = ['FIRSTNAME' => $contact['first_name'], 'LASTNAME' => $contact['last_name']];
        if ($extra) { // richiedono due campi personalizzati di testo creati in Brevo: TIPO_SOCIO e STATO_TESSERA
            $attrs['TIPO_SOCIO'] = $contact['type'];
            $attrs['STATO_TESSERA'] = $contact['card'];
        }
        $r = $this->call('POST', '/v3/contacts', ['email' => $contact['email'], 'attributes' => $attrs, 'listIds' => [(int) $list], 'updateEnabled' => true]);
        if (! $r->successful()) {
            throw $this->fail($r);
        }
    }

    public function remove(string $email, string $list): void
    {
        $r = $this->call('POST', '/v3/contacts/lists/'.(int) $list.'/contacts/remove', ['emails' => [$email]]);
        if (! $r->successful() && $r->status() !== 404) {
            throw $this->fail($r);
        }
    }

    public function check(): array
    {
        try {
            $r = $this->call('GET', '/v3/account');
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        if ($r->status() === 200) {
            return ['ok' => true, 'message' => 'Brevo: connessione riuscita.'];
        }

        return ['ok' => false, 'message' => in_array($r->status(), [401, 403], true) ? 'Brevo: la chiave API non è valida.' : 'Brevo non ha risposto come previsto (codice '.$r->status().'): riprova più tardi.'];
    }
}
