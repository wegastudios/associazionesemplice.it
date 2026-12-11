<?php

declare(strict_types=1);

use App\Modules\CopiaCloud\Destinations\CloudException;
use App\Modules\CopiaCloud\Destinations\CloudFile;
use App\Modules\CopiaCloud\Destinations\GoogleDrive;
use App\Modules\CopiaCloud\Destinations\OAuthDestination;
use App\Modules\CopiaCloud\Destinations\OneDrive;
use App\Modules\CopiaCloud\Models\CloudConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

/*
 * Google Drive e OneDrive (docs/COPIA_CLOUD.md) con risposte finte: rinnovo del permesso, niente doppioni, caricamento a
 * pezzi senza token, errori tradotti per il motore.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'saas.cloud_copy.google' => ['client_id' => 'app-g', 'client_secret' => 'segreto-g'],
        'saas.cloud_copy.microsoft' => ['client_id' => 'app-m', 'client_secret' => 'segreto-m'],
    ]);
    $this->org = $this->createOrg('Circolo Velico Lario');
    $this->tmp = (string) tempnam(sys_get_temp_dir(), 'cloud');
    // Un token d'accesso ancora buono, salvo dove la prova riguarda il rinnovo.
    $this->send = function (string $class, string $content = 'contenuto', ?array $token = null): array {
        file_put_contents($this->tmp, $content);
        $token ??= ['refresh_token' => 'rinnovo-1', 'access_token' => 'accesso-1', 'expires_at' => (string) (time() + 3000)];

        return $this->orgContext()->run($this->org->id, function () use ($class, $content, $token): array {
            $c = CloudConnection::query()->first() ?? new CloudConnection(['state' => 'active']);
            $c->fill(['provider' => $class === GoogleDrive::class ? 'google' : 'microsoft', 'token' => $token])->save();
            $file = new CloudFile(str_repeat('a', 64), ['Associazione Semplice', 'Anno fiscale 2026', 'Ricevute'], '2026-05-10 - ricevuta 1 (abc).pdf', 'application/pdf', $this->tmp, strlen($content));
            try {
                $result = app($class)->upload($c, $file);
            } catch (CloudException $e) {
                $result = 'errore:'.$e->failure->value;
            }

            return [$result, CloudConnection::query()->sole()->token];
        });
    };
});

afterEach(function (): void {
    @unlink($this->tmp);
});

it('su Google crea le cartelle, carica il file e non manda il token all\'indirizzo di caricamento', function (): void {
    $folders = 0;
    Http::fake(function (Request $r) use (&$folders) {
        return match (true) {
            str_contains($r->url(), 'uploadType=resumable') => Http::response([], 200, ['Location' => 'https://www.googleapis.com/sessione']),
            str_ends_with($r->url(), '/sessione') => Http::response(['id' => 'file-1']),
            $r->method() === 'POST' => Http::response(['id' => 'cartella-'.(++$folders)]),
            default => Http::response(['files' => []]),
        };
    });

    expect(($this->send)(GoogleDrive::class)[0])->toBe('file-1')->and($folders)->toBe(3);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'uploadType=resumable') && $r['parents'] === ['cartella-3']
        && $r['appProperties'] === ['as_key' => str_repeat('a', 64)] && $r->hasHeader('Authorization', 'Bearer accesso-1'));
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/sessione') && $r->body() === 'contenuto'
        && $r->hasHeader('Content-Range', 'bytes 0-8/9') && ! $r->hasHeader('Authorization'));
    Http::assertNotSent(fn (Request $r): bool => $r->method() === 'DELETE');
});

it('non ricarica un file che nel cloud c\'è già', function (string $class, array $answer): void {
    Http::fake(['*' => Http::response($answer)]);

    expect(($this->send)($class)[0])->toBe('gia-li');
    Http::assertSentCount(1);
})->with([
    'Google' => [GoogleDrive::class, ['files' => [['id' => 'gia-li']]]],
    'OneDrive' => [OneDrive::class, ['id' => 'gia-li']],
]);

it('su OneDrive carica nella cartella dell\'app senza sovrascrivere', function (): void {
    Http::fake(fn (Request $r) => $r->method() === 'GET' ? Http::response([], 404) : Http::response(['id' => 'file-2'], 201));

    expect(($this->send)(OneDrive::class)[0])->toBe('file-2');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'PUT' && $r->body() === 'contenuto'
        && str_contains($r->url(), '/special/approot:/Anno%20fiscale%202026/Ricevute/2026-05-10%20-%20ricevuta%201%20') && str_contains($r->url(), 'conflictBehavior=fail'));
});

it('carica a pezzi i file grandi e riprende da dove dice il servizio', function (string $class): void {
    $size = OAuthDestination::CHUNK + 5;
    $ranges = [];
    Http::fake(function (Request $r) use (&$ranges) {
        if (str_ends_with($r->url(), '/sessione')) {
            $ranges[] = $r->header('Content-Range')[0];

            return count($ranges) === 1
                ? Http::response(['nextExpectedRanges' => [OAuthDestination::CHUNK.'-']], str_contains($r->url(), 'google') ? 308 : 202, ['Range' => 'bytes=0-'.(OAuthDestination::CHUNK - 1)])
                : Http::response(['id' => 'grande'], 201);
        }

        return match (true) {
            str_contains($r->url(), 'uploadType=resumable') => Http::response([], 200, ['Location' => 'https://www.googleapis.com/sessione']),
            str_contains($r->url(), 'createUploadSession') => Http::response(['uploadUrl' => 'https://onedrive.example.test/sessione']),
            $r->method() === 'POST' => Http::response(['id' => 'cartella']),
            default => Http::response(['files' => []], str_contains($r->url(), 'google') ? 200 : 404),
        };
    });

    expect(($this->send)($class, str_repeat('x', $size))[0])->toBe('grande')
        ->and($ranges)->toBe(['bytes 0-'.(OAuthDestination::CHUNK - 1)."/{$size}", 'bytes '.OAuthDestination::CHUNK.'-'.($size - 1)."/{$size}"]);
})->with([GoogleDrive::class, OneDrive::class]);

it('rinnova il permesso scaduto o rifiutato e salva quello nuovo', function (): void {
    Http::fake(fn (Request $r) => match (true) {
        str_contains($r->url(), '/token') => Http::response(['access_token' => 'accesso-2', 'refresh_token' => 'rinnovo-2', 'expires_in' => 3600]),
        $r->hasHeader('Authorization', 'Bearer accesso-2') => Http::response(['id' => 'ok']),
        default => Http::response([], 401),
    });

    [$result, $token] = ($this->send)(OneDrive::class, token: ['refresh_token' => 'rinnovo-1']);
    expect($result)->toBe('ok')->and($token['refresh_token'])->toBe('rinnovo-2')->and($token['access_token'])->toBe('accesso-2');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/token') && $r['refresh_token'] === 'rinnovo-1' && $r['client_id'] === 'app-m');

    // Token che sembra buono ma il servizio rifiuta: si rinnova e si ripete.
    expect(($this->send)(OneDrive::class)[0])->toBe('ok');
});

it('chiede di ricollegare solo se il permesso non vale più, non se sono sbagliate le nostre credenziali', function (): void {
    Exceptions::fake();
    $error = 'invalid_grant';
    Http::fake(function () use (&$error) {
        return Http::response(['error' => $error, 'error_description' => 'dettaglio-riservato'], 400);
    });
    $old = ['refresh_token' => 'rinnovo-1'];
    expect(($this->send)(GoogleDrive::class, token: $old)[0])->toBe('errore:reconnect');
    Exceptions::assertNothingReported();

    $error = 'invalid_client';
    expect(($this->send)(GoogleDrive::class, token: $old)[0])->toBe('errore:unavailable');
    Exceptions::assertReported(fn (CloudException $e): bool => ! str_contains($e->getMessage(), 'riservato') && ! str_contains($e->getMessage(), 'rinnovo-1'));

    config(['saas.cloud_copy.google' => ['client_id' => null, 'client_secret' => null]]);
    expect(app(GoogleDrive::class)->configured())->toBeFalse()->and(($this->send)(GoogleDrive::class, token: $old)[0])->toBe('errore:unavailable');
});

it('traduce gli errori del servizio', function (string $class, int $status, array $body, string $failure): void {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(($this->send)($class)[0])->toBe('errore:'.$failure);
})->with([
    'Google, spazio finito' => [GoogleDrive::class, 403, ['error' => ['errors' => [['reason' => 'storageQuotaExceeded']]]], 'full'],
    'Google, troppe richieste' => [GoogleDrive::class, 403, ['error' => ['errors' => [['reason' => 'userRateLimitExceeded']]]], 'unavailable'],
    'Google, file rifiutato' => [GoogleDrive::class, 400, [], 'file'],
    'Google, guasto' => [GoogleDrive::class, 503, [], 'unavailable'],
    'OneDrive, spazio finito' => [OneDrive::class, 507, [], 'full'],
    'OneDrive, troppe richieste' => [OneDrive::class, 429, [], 'unavailable'],
    'OneDrive, accesso negato' => [OneDrive::class, 403, [], 'reconnect'],
]);

it('se il servizio non risponde riprova al giro dopo', function (): void {
    Http::fake(fn () => throw new ConnectionException('https://indirizzo-riservato.example.test'));

    expect(($this->send)(GoogleDrive::class)[0])->toBe('errore:unavailable');
});
