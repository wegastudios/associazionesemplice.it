<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use RuntimeException;
use SensitiveParameter;

/** Un fornitore che sa anche produrre immagini (oggi OpenAI e Gemini). */
interface ImageProvider
{
    /**
     * @return array{bytes: string, mime: string}
     *
     * @throws RuntimeException con un messaggio leggibile (mai la chiave né il corpo della risposta)
     */
    public function generateImage(#[SensitiveParameter] string $apiKey, string $model, string $prompt): array;
}
