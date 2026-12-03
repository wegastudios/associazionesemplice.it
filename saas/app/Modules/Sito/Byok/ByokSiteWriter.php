<?php

declare(strict_types=1);

namespace App\Modules\Sito\Byok;

use App\Modules\Sito\Contracts\SiteWriter;
use App\Modules\Sito\Contracts\WriterRequest;
use RuntimeException;

/** Scrive il sito con il fornitore e la chiave dell'associazione. L'uscita passa comunque dal validatore. */
final readonly class ByokSiteWriter implements SiteWriter
{
    public function __construct(private AiProvider $provider, private string $apiKey, private string $model) {}

    public function write(WriterRequest $request): array
    {
        $raw = $this->provider->complete($this->apiKey, $this->model, SitePrompt::system(), SitePrompt::user($request));
        $raw = trim($raw);
        if (str_starts_with($raw, '```')) {
            $raw = trim((string) preg_replace('/^```[a-z]*\s*|\s*```$/i', '', $raw));
        }
        $spec = json_decode($raw, true);
        if (! is_array($spec) || array_is_list($spec)) {
            throw new RuntimeException('La risposta del fornitore non era una specifica del sito.');
        }
        /** @var array<string, mixed> $spec */

        return $spec;
    }
}
