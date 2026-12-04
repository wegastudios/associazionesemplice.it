<?php

declare(strict_types=1);

namespace App\Modules\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use RuntimeException;
use Throwable;

/**
 * Esito dell'ultimo invio alla copia esterna, per la pagina, il controllo di salute e gli avvisi (uno per guasto). Nella
 * cache: se si perde, al giro dopo si ricostruisce (al peggio arriva un avviso in più).
 */
final readonly class ExternalState
{
    private const KEY = 'saas:backup:external:stato';

    public function __construct(private Cache $cache) {}

    /** @return array{ok_at: string|null, error_since: string|null, reason: string|null, notified: bool} */
    public function get(): array
    {
        try {
            $v = $this->cache->get(self::KEY);
        } catch (Throwable) {
            $v = null;
        }
        $v = is_array($v) ? $v : [];

        return [
            'ok_at' => is_string($v['ok_at'] ?? null) ? $v['ok_at'] : null,
            'error_since' => is_string($v['error_since'] ?? null) ? $v['error_since'] : null,
            'reason' => is_string($v['reason'] ?? null) ? $v['reason'] : null,
            'notified' => ($v['notified'] ?? false) === true,
        ];
    }

    public function errorSince(): ?string
    {
        return $this->get()['error_since'];
    }

    public function notified(): bool
    {
        return $this->get()['notified'];
    }

    /** @return string inizio del guasto, per l'avviso (gg/mm/aaaa hh:mm) */
    public function failed(CarbonImmutable $now, string $reason): string
    {
        $s = $this->get();
        $s['error_since'] ??= $now->timezone('Europe/Rome')->format('d/m/Y H:i');
        $s['reason'] = $reason;
        $this->put($s);

        return $s['error_since'];
    }

    public function markNotified(): void
    {
        $this->put(['notified' => true] + $this->get());
    }

    public function succeeded(CarbonImmutable $now): void
    {
        $this->put(['ok_at' => $now->toIso8601String(), 'error_since' => null, 'reason' => null, 'notified' => false]);
    }

    /** Motivo corto, senza indirizzi né credenziali (finisce nei log e nell'email). */
    public static function reason(Throwable $e): string
    {
        return match (class_basename($e)) {
            'UnableToConnectToSftpHost' => 'server non raggiungibile',
            'UnableToEstablishAuthenticityOfHost' => 'l\'impronta del server non corrisponde',
            'UnableToAuthenticate', 'UnableToLoadPrivateKey' => 'accesso rifiutato (utente, chiave o password)',
            'UnableToWriteFile' => 'scrittura non riuscita nella cartella',
            'UnableToDeleteFile' => 'cancellazione delle copie scadute non riuscita',
            'UnableToListContents', 'UnableToCheckExistence', 'UnableToRetrieveMetadata' => 'lettura della cartella non riuscita',
            default => $e instanceof RuntimeException && ! str_contains(get_class($e), '\\Flysystem\\') && ! str_contains(get_class($e), 'phpseclib')
                ? mb_substr($e->getMessage(), 0, 200) : 'errore imprevisto ('.class_basename($e).')',
        };
    }

    /** @param array<string, mixed> $state */
    private function put(array $state): void
    {
        try {
            $this->cache->forever(self::KEY, $state);
        } catch (Throwable) {
            // Cache non scrivibile: al giro dopo si riprova.
        }
    }
}
