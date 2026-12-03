<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use App\Modules\Ai\Services\ModelCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;

final class AnthropicProvider implements AiProvider
{
    public static function id(): string
    {
        return 'anthropic';
    }

    public static function label(): string
    {
        return 'Anthropic (Claude)';
    }

    /** @return list<string> */
    public static function models(): array
    {
        return ModelCatalog::recommended(self::id());
    }

    public function listModels(#[SensitiveParameter] string $apiKey): array
    {
        try {
            $r = Http::withHeaders(['x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01'])->acceptJson()->timeout(20)->get('https://api.anthropic.com/v1/models', ['limit' => 100]);
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());

        return Failures::ids($r->json('data'), 'id');
    }

    public function complete(#[SensitiveParameter] string $apiKey, string $model, string $system, string $user, bool $json = true): string
    {
        try {
            $r = Http::withHeaders(['x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01'])->acceptJson()->timeout(120)
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model,
                    'max_tokens' => $json ? 16000 : 50,
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $user]],
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());
        $text = $r->json('content.0.text');
        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('Il fornitore ha risposto in un formato inatteso.');
        }

        return $text;
    }
}
