<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Destinations;

use App\Modules\CopiaCloud\Models\CloudConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Google Drive con il solo permesso `drive.file`: si vedono soltanto i file e le cartelle creati da qui. Ognuno porta la sua
 * chiave nelle proprietà dell'app, così si ritrova anche se l'associazione lo rinomina o lo sposta.
 */
final class GoogleDrive extends OAuthDestination
{
    private const FILES = 'https://www.googleapis.com/drive/v3/files';

    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id';

    private const FOLDER = 'application/vnd.google-apps.folder';

    private const KEY = 'as_key';

    /** @var array<string, string> cartelle già trovate o create in questo giro, per associazione e percorso */
    private array $folders = [];

    public function provider(): string
    {
        return 'google';
    }

    public function label(): string
    {
        return 'Google Drive';
    }

    public function upload(CloudConnection $connection, CloudFile $file): string
    {
        $found = $this->find($connection, $file->key);
        if ($found !== null) {
            return $found;
        }

        $meta = ['name' => $file->name, 'parents' => [$this->folder($connection, $file->folders)], 'appProperties' => [self::KEY => $file->key]];
        $session = $this->call($connection, static fn (PendingRequest $http): Response => $http
            ->withHeaders(['X-Upload-Content-Type' => $file->mime, 'X-Upload-Content-Length' => (string) $file->bytes])
            ->post(self::UPLOAD, $meta))->header('Location');
        if (! str_starts_with($session, 'https://')) {
            throw new CloudException(CloudFailure::Unavailable);
        }

        return self::id($this->sendChunks($session, $file, static fn (Response $r): ?int => preg_match('/^bytes=0-(\d+)$/', $r->header('Range'), $m) === 1 ? (int) $m[1] + 1 : null));
    }

    protected function tokenUrl(): string
    {
        return 'https://oauth2.googleapis.com/token';
    }

    protected function consentUrl(): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth';
    }

    protected function fileScope(): string
    {
        return 'https://www.googleapis.com/auth/drive.file';
    }

    protected function consentOptions(): array
    {
        return ['access_type' => 'offline', 'prompt' => 'consent select_account'];
    }

    protected function refusal(Response $response): CloudFailure
    {
        return match ($response->json('error.errors.0.reason')) {
            'storageQuotaExceeded' => CloudFailure::Full,
            'rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'accessNotConfigured' => CloudFailure::Unavailable,
            'insufficientPermissions' => CloudFailure::Reconnect,
            default => CloudFailure::File,
        };
    }

    /** @param  list<string>  $path */
    private function folder(CloudConnection $connection, array $path): string
    {
        $parent = 'root';
        $done = '';
        foreach ($path as $name) {
            $done .= '/'.$name;
            $cached = $connection->org_id.$done;
            if (! isset($this->folders[$cached])) {
                // Legata all'associazione: due sullo stesso account hanno cartelle separate, e chi ricollega ritrova le sue.
                $key = hash('sha256', 'cartella|'.$cached);
                $this->folders[$cached] = $this->find($connection, $key) ?? self::id($this->call($connection, static fn (PendingRequest $http): Response => $http
                    ->post(self::FILES.'?fields=id', ['name' => $name, 'mimeType' => self::FOLDER, 'parents' => [$parent], 'appProperties' => [self::KEY => $key]])));
            }
            $parent = $this->folders[$cached];
        }

        return $parent;
    }

    /** Il file o la cartella con questa chiave, se c'è e non è nel cestino. */
    private function find(CloudConnection $connection, string $key): ?string
    {
        $id = $this->call($connection, static fn (PendingRequest $http): Response => $http->get(self::FILES, [
            'q' => "appProperties has { key='".self::KEY."' and value='{$key}' } and trashed = false",
            'fields' => 'files(id)',
            'pageSize' => 1,
        ]))->json('files.0.id');

        return is_string($id) && $id !== '' ? $id : null;
    }
}
