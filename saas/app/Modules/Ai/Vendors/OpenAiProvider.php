<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use App\Modules\Ai\Services\ModelCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;

final class OpenAiProvider extends ChatCompletionsProvider implements ImageProvider
{
    public static function id(): string
    {
        return 'openai';
    }

    public static function label(): string
    {
        return 'OpenAI';
    }

    /** @return list<string> */
    public static function models(): array
    {
        return ModelCatalog::recommended(self::id());
    }

    protected function url(): string
    {
        return 'https://api.openai.com/v1/chat/completions';
    }

    protected function modelsUrl(): string
    {
        return 'https://api.openai.com/v1/models';
    }

    public function generateImage(#[SensitiveParameter] string $apiKey, string $model, string $prompt): array
    {
        try {
            $r = Http::withToken($apiKey)->acceptJson()->timeout(180)->post('https://api.openai.com/v1/images/generations', ['model' => $model, 'prompt' => $prompt, 'size' => '1024x1024', 'n' => 1]);
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());
        $b64 = $r->json('data.0.b64_json');
        $bytes = is_string($b64) ? base64_decode($b64, true) : false;
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Il fornitore ha risposto in un formato inatteso.');
        }

        return ['bytes' => $bytes, 'mime' => 'image/png'];
    }
}
