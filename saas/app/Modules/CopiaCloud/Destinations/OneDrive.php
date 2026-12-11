<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Destinations;

use App\Modules\CopiaCloud\Models\CloudConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * OneDrive, personale o di Microsoft 365, con il solo permesso sulla cartella dell'app (`Files.ReadWrite.AppFolder`). Il nome
 * del file contiene un pezzo dell'impronta: se a quel percorso c'è già un file è la stessa copia, e non si sovrascrive mai.
 */
final class OneDrive extends OAuthDestination
{
    private const ROOT = 'https://graph.microsoft.com/v1.0/me/drive/special/approot:/';

    /** Fino a qui un solo invio; oltre, a pezzi. */
    private const SIMPLE = 4 * 1024 * 1024;

    public function provider(): string
    {
        return 'microsoft';
    }

    public function label(): string
    {
        return 'OneDrive';
    }

    public function upload(CloudConnection $connection, CloudFile $file): string
    {
        // La cartella dell'app si chiama già «Associazione Semplice»: la prima delle nostre sarebbe un doppione.
        $item = self::ROOT.implode('/', array_map(rawurlencode(...), [...array_slice($file->folders, 1), $file->name]));
        $found = $this->call($connection, static fn (PendingRequest $http): Response => $http->get($item.'?$select=id'), [404]);
        if ($found->successful()) {
            return self::id($found);
        }

        if ($file->bytes <= self::SIMPLE) {
            $body = (string) file_get_contents($file->localPath);

            return self::id($this->call($connection, static fn (PendingRequest $http): Response => $http
                ->withBody($body, $file->mime)->put($item.':/content?@microsoft.graph.conflictBehavior=fail')));
        }

        $url = $this->call($connection, static fn (PendingRequest $http): Response => $http
            ->post($item.':/createUploadSession', ['item' => ['@microsoft.graph.conflictBehavior' => 'fail']]))->json('uploadUrl');
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new CloudException(CloudFailure::Unavailable);
        }

        return self::id($this->sendChunks($url, $file, static function (Response $r): ?int {
            $range = $r->json('nextExpectedRanges.0');

            return is_string($range) && preg_match('/^(\d+)-/', $range, $m) === 1 ? (int) $m[1] : null;
        }));
    }

    protected function tokenUrl(): string
    {
        return 'https://login.microsoftonline.com/common/oauth2/v2.0/token';
    }

    protected function consentUrl(): string
    {
        return 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize';
    }

    protected function fileScope(): string
    {
        return 'Files.ReadWrite.AppFolder';
    }

    protected function extraScope(): string
    {
        return 'offline_access';
    }

    protected function consentOptions(): array
    {
        return ['response_mode' => 'query', 'prompt' => 'select_account'];
    }

    protected function refusal(Response $response): CloudFailure
    {
        return match (true) {
            $response->status() === 507, $response->json('error.code') === 'quotaLimitReached' => CloudFailure::Full,
            $response->status() === 403 => CloudFailure::Reconnect,
            default => CloudFailure::File,
        };
    }
}
