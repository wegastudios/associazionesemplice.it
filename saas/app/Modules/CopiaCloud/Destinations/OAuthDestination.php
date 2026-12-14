<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Destinations;

use App\Modules\CopiaCloud\Models\CloudConnection;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SensitiveParameter;

/**
 * Parte comune di Google Drive e OneDrive: rinnovo del permesso, errori e caricamento a pezzi. Gli errori non portano mai con
 * sé la risposta del servizio, gli indirizzi di caricamento o i token.
 */
abstract class OAuthDestination implements CloudDestination
{
    /** Pezzo di un caricamento: multiplo di 256 KiB (Google) e di 320 KiB (Microsoft). */
    public const CHUNK = 10 * 1024 * 1024;

    /** Il token d'accesso si rinnova se manca meno di questo alla scadenza, in secondi. */
    private const MARGIN = 120;

    public function __construct(private readonly Http $http, private readonly Repository $config) {}

    abstract protected function tokenUrl(): string;

    /** Pagina del servizio dove l'associazione dà il permesso. */
    abstract protected function consentUrl(): string;

    /** Il permesso sui file, il minimo che serve. */
    abstract protected function fileScope(): string;

    /** Altri permessi da chiedere insieme a quello sui file. */
    protected function extraScope(): string
    {
        return '';
    }

    /** @return array<string, string> quel che serve al servizio per dare anche il permesso che dura (refresh token) */
    abstract protected function consentOptions(): array;

    /** Il motivo di un rifiuto che non è permesso scaduto, troppe richieste o guasto del servizio. */
    abstract protected function refusal(Response $response): CloudFailure;

    /** C'è l'app registrata presso il servizio (identificativo e segreto nel file d'ambiente). */
    public function configured(): bool
    {
        return $this->setting('client_id') !== '' && $this->setting('client_secret') !== '';
    }

    /** Indirizzo a cui mandare chi collega. $verifier è il segreto PKCE: qui ne parte solo l'impronta. */
    public function authorizationUrl(string $state, #[SensitiveParameter] string $verifier, string $returnUrl): string
    {
        return $this->consentUrl().'?'.http_build_query([
            'client_id' => $this->setting('client_id'),
            'redirect_uri' => $returnUrl,
            'response_type' => 'code',
            'scope' => trim($this->fileScope().' '.$this->extraScope()),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ] + $this->consentOptions(), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Scambia il codice del ritorno con il permesso da salvare.
     *
     * @return array<string, string>
     *
     * @throws CloudException Reconnect se il servizio non ha dato il permesso che serve
     */
    public function exchange(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier, string $returnUrl): array
    {
        $res = $this->send(fn (): Response => $this->client()->asForm()->post($this->tokenUrl(), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $returnUrl,
            'client_id' => $this->setting('client_id'),
            'client_secret' => $this->setting('client_secret'),
        ]));
        if (! $res->successful()) {
            if ($res->json('error') === 'invalid_grant') {
                throw new CloudException(CloudFailure::Reconnect);
            }
            $e = new CloudException(CloudFailure::Unavailable, 'Copia nel cloud: '.$this->provider().' non completa il collegamento (HTTP '.$res->status().').');
            if ($res->clientError() && $res->status() !== 429) {
                report($e);
            }

            throw $e;
        }
        $access = $res->json('access_token');
        $refresh = $res->json('refresh_token');
        $scope = $res->json('scope');
        // Chi collega può togliere il permesso sui file nella pagina del servizio: senza, non si salva niente.
        if (! is_string($access) || $access === '' || ! is_string($refresh) || $refresh === ''
            || (is_string($scope) && ! str_contains(strtolower($scope), strtolower($this->fileScope())))) {
            throw new CloudException(CloudFailure::Reconnect);
        }
        $seconds = $res->json('expires_in');

        return [
            'refresh_token' => $refresh,
            'access_token' => $access,
            'expires_at' => (string) (CarbonImmutable::now()->getTimestamp() + (is_numeric($seconds) ? (int) $seconds : 0)),
        ];
    }

    /**
     * Una chiamata con il token dell'associazione; se il servizio lo rifiuta (401) si rinnova e si ripete una volta.
     *
     * @param  Closure(PendingRequest): Response  $request
     * @param  list<int>  $accept  risposte non riuscite che il chiamante gestisce da sé
     *
     * @throws CloudException
     */
    protected function call(CloudConnection $connection, Closure $request, array $accept = []): Response
    {
        $token = $this->accessToken($connection);
        $res = $this->send(fn (): Response => $request($this->client()->withToken($token)));
        if ($res->status() === 401) {
            $token = $this->accessToken($connection, true);
            $res = $this->send(fn (): Response => $request($this->client()->withToken($token)));
        }
        if ($res->successful() || in_array($res->status(), $accept, true)) {
            return $res;
        }

        throw new CloudException($this->failure($res));
    }

    /**
     * Manda il file a pezzi all'indirizzo di caricamento, che vale da solo: il token non si manda.
     *
     * @param  Closure(Response): ?int  $next  da quale byte riprendere, o null se la risposta non lo dice
     *
     * @throws CloudException
     */
    protected function sendChunks(string $url, CloudFile $file, Closure $next): Response
    {
        $in = fopen($file->localPath, 'rb');
        if ($in === false) {
            throw new CloudException(CloudFailure::File);
        }
        try {
            $offset = 0;
            while (true) {
                fseek($in, $offset);
                $body = (string) stream_get_contents($in, self::CHUNK);
                $headers = $file->bytes === 0 ? [] : ['Content-Range' => 'bytes '.$offset.'-'.($offset + strlen($body) - 1).'/'.$file->bytes];
                $res = $this->send(fn (): Response => $this->client()->withHeaders($headers)->withBody($body, $file->mime)->put($url));
                if (in_array($res->status(), [200, 201], true)) {
                    return $res;
                }
                if (! in_array($res->status(), [202, 308], true)) {
                    // Indirizzo di caricamento scaduto: si ricomincia al prossimo tentativo, il permesso non c'entra.
                    throw new CloudException(in_array($res->status(), [401, 404, 410], true) ? CloudFailure::File : $this->failure($res));
                }
                $from = $next($res);
                if ($from === null || $from <= $offset || $from >= $file->bytes) {
                    throw new CloudException(CloudFailure::Unavailable);
                }
                $offset = $from;
            }
        } finally {
            fclose($in);
        }
    }

    /** @throws CloudException se la risposta riuscita non ha l'identificativo */
    protected static function id(Response $response): string
    {
        $id = $response->json('id');

        return is_string($id) && $id !== '' ? $id : throw new CloudException(CloudFailure::Unavailable);
    }

    private function failure(Response $response): CloudFailure
    {
        $status = $response->status();

        return match (true) {
            $status === 401 => CloudFailure::Reconnect,
            $status === 429, $status >= 500 && $status !== 507 => CloudFailure::Unavailable,
            default => $this->refusal($response),
        };
    }

    /** @throws CloudException */
    private function accessToken(CloudConnection $connection, bool $renew = false): string
    {
        $token = $connection->token ?? [];
        $now = CarbonImmutable::now()->getTimestamp();
        $access = $token['access_token'] ?? '';
        if (! $renew && $access !== '' && (int) ($token['expires_at'] ?? 0) > $now + self::MARGIN) {
            return $access;
        }
        $refresh = $token['refresh_token'] ?? '';
        if ($refresh === '') {
            throw new CloudException(CloudFailure::Reconnect);
        }
        if (! $this->configured()) {
            throw new CloudException(CloudFailure::Unavailable);
        }

        $res = $this->send(fn (): Response => $this->client()->asForm()->post($this->tokenUrl(), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id' => $this->setting('client_id'),
            'client_secret' => $this->setting('client_secret'),
        ]));
        $access = $res->json('access_token');
        if (! $res->successful() || ! is_string($access) || $access === '') {
            if (in_array($res->json('error'), ['invalid_grant', 'interaction_required', 'consent_required'], true)) {
                throw new CloudException(CloudFailure::Reconnect);
            }
            $e = new CloudException(CloudFailure::Unavailable, 'Copia nel cloud: '.$this->provider().' non rinnova il permesso (HTTP '.$res->status().').');
            // Credenziali della nostra app sbagliate o scadute: ricollegare non serve, deve saperlo chi gestisce la piattaforma.
            if ($res->clientError() && $res->status() !== 429) {
                report($e);
            }

            throw $e;
        }
        $seconds = $res->json('expires_in');
        $rotated = $res->json('refresh_token');
        $connection->token = [
            'refresh_token' => is_string($rotated) && $rotated !== '' ? $rotated : $refresh,
            'access_token' => $access,
            'expires_at' => (string) ($now + (is_numeric($seconds) ? (int) $seconds : 0)),
        ];
        $connection->save();

        return $access;
    }

    /**
     * @param  Closure(): Response  $request
     *
     * @throws CloudException
     */
    private function send(Closure $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            // Senza l'errore originale: contiene l'indirizzo, che per un caricamento vale come una chiave.
            throw new CloudException(CloudFailure::Unavailable);
        }
    }

    private function client(): PendingRequest
    {
        return $this->http->acceptJson()->withoutRedirecting()->connectTimeout(10)->timeout(120);
    }

    private function setting(string $key): string
    {
        $value = $this->config->get('saas.cloud_copy.'.$this->provider().'.'.$key);

        return is_string($value) ? $value : '';
    }
}
