<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Gateways;

use App\Modules\Comunicazioni\Rules\NewsletterRules;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;

/**
 * Newsletter con Mailchimp: audience e contatti (chiave API del tipo «abc…-us21»). Dal MailchimpNewsletter del plugin.
 * Chi si è già disiscritto da Mailchimp resta disiscritto: il gestionale non lo reiscrive mai.
 *
 * @phpstan-import-type Contact from NewsletterGateway
 */
final class MailchimpNewsletter implements NewsletterGateway
{
    /** @param  array<string, string>  $cfg */
    public function __construct(#[SensitiveParameter] private readonly array $cfg) {}

    public function id(): string
    {
        return 'mailchimp';
    }

    public function label(): string
    {
        return 'Mailchimp';
    }

    public static function fields(): array
    {
        return ['newsletter_mailchimp_key' => 'Chiave API di Mailchimp (finisce con -us21 o simile)'];
    }

    public static function secretFields(): array
    {
        return ['newsletter_mailchimp_key'];
    }

    public function missing(): string
    {
        $key = trim($this->cfg['newsletter_mailchimp_key'] ?? '');
        if ($key === '') {
            return 'Inserisci la chiave API di Mailchimp.';
        }

        return NewsletterRules::mailchimpDc($key) === '' ? 'La chiave di Mailchimp deve finire con una sigla come «-us21»: copiala per intero.' : '';
    }

    private function key(): string
    {
        return trim($this->cfg['newsletter_mailchimp_key'] ?? '');
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth('associazionesemplice', $this->key())->acceptJson()->timeout(20);
    }

    /** @param  array<string, mixed>|null  $json */
    private function call(string $method, string $path, ?array $json = null): Response
    {
        $url = 'https://'.NewsletterRules::mailchimpDc($this->key()).'.api.mailchimp.com/3.0'.$path;
        try {
            $client = $this->client();
            if ($json !== null) {
                $client = $client->asJson();
            }

            return $client->send($method, $url, $json !== null ? ['json' => $json] : []);
        } catch (ConnectionException) {
            throw new RuntimeException('Mailchimp non risponde: riprova più tardi.');
        }
    }

    private function fail(Response $r): RuntimeException
    {
        $data = $r->json();
        $msg = is_array($data) && isset($data['detail']) && is_scalar($data['detail']) ? (string) $data['detail'] : null;

        return new RuntimeException(ProviderMessage::of('Mailchimp', $r->status(), $msg, [$this->cfg['newsletter_mailchimp_key'] ?? '']));
    }

    /** @return array<int|string, string> */
    public function lists(): array
    {
        $r = $this->call('GET', '/lists?count=100&fields=lists.id,lists.name');
        $data = $r->json();
        if ($r->status() !== 200 || ! is_array($data)) {
            throw $this->fail($r);
        }
        $out = [];
        $lists = is_array($data['lists'] ?? null) ? $data['lists'] : [];
        foreach ($lists as $l) {
            if (is_array($l) && ! empty($l['id']) && is_scalar($l['id'])) {
                $out[(string) $l['id']] = is_scalar($l['name'] ?? null) ? (string) $l['name'] : (string) $l['id'];
            }
        }

        return $out;
    }

    public function subscribe(array $contact, string $list, bool $extra): void
    {
        $hash = NewsletterRules::mailchimpHash($contact['email']);
        // Solo `status_if_new`: un contatto già presente (anche disiscritto) mantiene il suo stato, si aggiornano solo i dati.
        $r = $this->call('PUT', '/lists/'.rawurlencode($list).'/members/'.$hash, [
            'email_address' => $contact['email'], 'status_if_new' => 'subscribed',
            'merge_fields' => ['FNAME' => $contact['first_name'], 'LNAME' => $contact['last_name']],
        ]);
        if (! $r->successful()) {
            throw $this->fail($r);
        }
        if ($extra) { // tipo di socio e stato della tessera come etichette (si creano da sole)
            $tags = [];
            foreach (['attiva', 'scaduta', 'sospesa', 'nessuna'] as $state) {
                $tags[] = ['name' => 'Tessera '.$state, 'status' => $state === $contact['card'] ? 'active' : 'inactive'];
            }
            if ($contact['type'] !== '') {
                $tags[] = ['name' => 'Tipo: '.$contact['type'], 'status' => 'active'];
            }
            $t = $this->call('POST', '/lists/'.rawurlencode($list).'/members/'.$hash.'/tags', ['tags' => $tags]);
            if (! $t->successful()) {
                throw $this->fail($t);
            }
        }
    }

    public function remove(string $email, string $list): void
    {
        $r = $this->call('PATCH', '/lists/'.rawurlencode($list).'/members/'.NewsletterRules::mailchimpHash($email), ['status' => 'unsubscribed']);
        if (! $r->successful() && $r->status() !== 404) {
            throw $this->fail($r);
        }
    }

    public function check(): array
    {
        try {
            $r = $this->call('GET', '/ping');
        } catch (RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        if ($r->status() === 200) {
            return ['ok' => true, 'message' => 'Mailchimp: connessione riuscita.'];
        }

        return ['ok' => false, 'message' => in_array($r->status(), [401, 403], true) ? 'Mailchimp: la chiave API non è valida.' : 'Mailchimp: risposta inattesa ('.$r->status().').'];
    }
}
