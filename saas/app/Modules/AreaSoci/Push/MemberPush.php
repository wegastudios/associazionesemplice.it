<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Push;

use App\Modules\AreaSoci\Contracts\MemberNotifications;
use App\Modules\AreaSoci\Models\PushKeys;
use App\Modules\AreaSoci\Models\PushSubscription;
use App\Modules\AreaSoci\Pwa\AreaApp;
use App\Modules\AreaSoci\Services\MemberAccessError;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContacts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Factory as Http;
use SensitiveParameter;
use Throwable;

/**
 * Notifiche push ai dispositivi dei soci (dal Push del plugin): dispositivi (uno per browser o telefono) e invio.
 * Spente di default; le email continuano a partire come sempre. Le chiavi VAPID sono per associazione e la privata resta cifrata.
 * Chi consegna è sempre un modulo: da qui un socio non può farsi mandare messaggi con testi suoi.
 */
final readonly class MemberPush implements MemberNotifications
{
    public const MAX_PER_PERSON = 10;

    public const MAX_SEND = 300;

    /** Secondi al massimo per ogni invio: le notifiche non devono rallentare il resto. */
    public const TIME_BUDGET = 8.0;

    /** Dopo tanti errori di fila il dispositivo si toglie. */
    public const MAX_FAILURES = 5;

    public function __construct(private Http $http, private AreaApp $app, private OrgContacts $contacts, private AuditLog $audit) {}

    public function enabled(): bool
    {
        return $this->app->pushEnabled();
    }

    // ---------- Chiavi VAPID ----------

    /** @return array{public: string, pem: string} chiavi dell'associazione (create alla prima richiesta) */
    public function vapid(): array
    {
        $k = PushKeys::query()->first();
        if ($k !== null && $k->private_key !== '') {
            return ['public' => $k->public_key, 'pem' => $k->private_key];
        }
        $pair = WebPushCrypto::newKeypair();
        $conn = PushKeys::query()->getConnection();
        try {
            $conn->transaction(static fn () => PushKeys::query()->create(['public_key' => WebPushCrypto::b64u($pair['public']), 'private_key' => $pair['pem']])); // punto di ripristino: l'errore non rovina la transazione
        } catch (UniqueConstraintViolationException) {
            // Un'altra richiesta le ha create nello stesso istante (UNIQUE su org_id): si usano le sue.
            $k = PushKeys::query()->first();
            if ($k !== null && $k->private_key !== '') {
                return ['public' => $k->public_key, 'pem' => $k->private_key];
            }
        }

        return ['public' => WebPushCrypto::b64u($pair['public']), 'pem' => $pair['pem']];
    }

    public function publicKey(): string
    {
        return $this->vapid()['public'];
    }

    /** Nuove chiavi: tutti i dispositivi smettono di funzionare e vanno rifatti. */
    public function resetKeys(): void
    {
        PushSubscription::query()->delete();
        PushKeys::query()->delete();
        $this->audit->record('push.keys_reset', 'app.push_keys', null, []);
    }

    // ---------- Dispositivi ----------

    /**
     * @param  array{endpoint: string, p256dh: string, auth: string}  $sub
     *
     * @throws MemberAccessError
     */
    public function subscribe(string $personId, array $sub, string $userAgent = '', ?string $sessionId = null): void
    {
        if (! WebPushCrypto::allowedEndpoint($sub['endpoint'])) {
            throw new MemberAccessError('Questo telefono o browser non può ricevere le notifiche.');
        }
        $pub = WebPushCrypto::unb64u($sub['p256dh']);
        if (strlen($pub) !== 65 || $pub[0] !== "\x04" || strlen(WebPushCrypto::unb64u($sub['auth'])) < 16 || strlen($sub['auth']) > 40) {
            throw new MemberAccessError('Le notifiche non si sono attivate: riprova.');
        }
        $hash = hash('sha256', $sub['endpoint']);
        $data = ['person_id' => $personId, 'session_id' => $sessionId, 'sub' => $sub, 'ua' => mb_substr($userAgent, 0, 190), 'failures' => 0];
        $existing = PushSubscription::query()->where('endpoint_hash', $hash)->first();
        if ($existing !== null) {
            $existing->update($data);

            return;
        }
        if (PushSubscription::query()->where('person_id', $personId)->count() >= self::MAX_PER_PERSON) {
            throw new MemberAccessError('Hai già '.self::MAX_PER_PERSON.' dispositivi con le notifiche attive: disattivane qualcuno.');
        }
        PushSubscription::query()->create($data + ['endpoint_hash' => $hash]);
    }

    public function unsubscribe(string $personId, string $endpoint): void
    {
        PushSubscription::query()->where('person_id', $personId)->where('endpoint_hash', hash('sha256', $endpoint))->delete();
    }

    /** Toglie tutti i dispositivi di una persona (eliminata, anonimizzata o che esce ovunque). */
    public function forgetPerson(string $personId): void
    {
        PushSubscription::query()->where('person_id', $personId)->delete();
    }

    public function devices(string $personId): int
    {
        return PushSubscription::query()->where('person_id', $personId)->count();
    }

    // ---------- Invio ----------

    /**
     * Manda una notifica ai dispositivi di alcune persone. Il testo è breve e senza markup; l'indirizzo resta nell'area soci.
     *
     * @param  list<string>  $personIds
     * @return int notifiche consegnate al servizio di push
     */
    public function notify(array $personIds, string $title, string $body, string $url = ''): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        if ($personIds === []) {
            return 0;
        }
        // Per un minore la notifica arriva anche al genitore o tutore che usa l'area soci al suo posto.
        $guardians = PushSubscription::query()->getConnection()->table('app.guardians')->whereIn('person_id', $personIds)->where('is_operative', true)->pluck('guardian_person_id')->all();
        $personIds = array_values(array_unique([...$personIds, ...array_filter($guardians, 'is_string')]));
        $subs = PushSubscription::query()->whereIn('person_id', $personIds)->orderBy('id')->limit(self::MAX_SEND)->get();
        if ($subs->isEmpty()) {
            return 0;
        }
        $payload = json_encode([
            'title' => mb_substr(trim(strip_tags($title)), 0, 80),
            'body' => mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($body))), 0, 240),
            'url' => self::areaPath($url),
            'icon' => '/assets/brand/icona-192.png',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $vapid = $this->vapid();
        $email = $this->contacts->email();
        $subject = 'mailto:'.($email !== null && $email !== '' ? $email : 'info@associazionesemplice.it');
        $sent = 0;
        $until = microtime(true) + self::TIME_BUDGET;
        foreach ($subs as $s) {
            if (microtime(true) > $until) {
                break; // chi resta indietro riceve comunque l'email
            }
            try {
                $r = $this->send($s->sub, $payload, $vapid['public'], $vapid['pem'], $subject);
            } catch (Throwable) {
                $r = ['ok' => false, 'gone' => false, 'code' => 0]; // tempo scaduto o rete: conta come errore
            }
            if ($r['ok']) {
                $sent++;
                $s->update(['last_ok_at' => now(), 'failures' => 0]);
            } elseif ($r['gone'] || $s->failures + 1 >= self::MAX_FAILURES) {
                $s->delete(); // il dispositivo ha tolto le notifiche, o non risponde più
            } else {
                $s->update(['failures' => $s->failures + 1]);
            }
        }

        return $sent;
    }

    /** Dove porta il tocco sulla notifica: solo «/area» o un suo percorso, senza «..», doppie barre, a capo o indirizzi esterni; altrimenti «/area». */
    private static function areaPath(string $url): string
    {
        $ok = ($url === '/area' || str_starts_with($url, '/area/') || str_starts_with($url, '/area?'))
            && ! str_contains($url, '..') && ! str_contains($url, '//') && ! str_contains($url, '\\') && preg_match('/[\x00-\x20\x7f]/', $url) !== 1;

        return $ok ? $url : '/area';
    }

    /**
     * @param  array{endpoint: string, p256dh: string, auth: string}  $sub
     * @return array{ok: bool, gone: bool, code: int}
     */
    private function send(array $sub, string $payload, string $vapidPublic, #[SensitiveParameter] string $vapidPem, string $subject, int $ttl = 86400): array
    {
        $p = parse_url($sub['endpoint']);
        $audience = (is_array($p) ? ($p['scheme'] ?? 'https') : 'https').'://'.(is_array($p) ? ($p['host'] ?? '') : '');
        $jwt = WebPushCrypto::jwt($audience, $subject, $vapidPem);
        $body = WebPushCrypto::encrypt($payload, WebPushCrypto::unb64u($sub['p256dh']), WebPushCrypto::unb64u($sub['auth']));
        $res = $this->http->withHeaders(['Content-Encoding' => 'aes128gcm', 'TTL' => (string) $ttl, 'Urgency' => 'normal', 'Authorization' => 'vapid t='.$jwt.', k='.$vapidPublic])
            ->withBody($body, 'application/octet-stream')->connectTimeout(3)->timeout(5)->withoutRedirecting()->post($sub['endpoint']);
        $code = $res->status();

        return ['ok' => $code >= 200 && $code < 300, 'gone' => $code === 404 || $code === 410, 'code' => $code];
    }
}
