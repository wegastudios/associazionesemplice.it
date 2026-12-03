<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use App\Modules\Ai\Services\ModelCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GeminiProvider implements AiProvider
{
    public static function id(): string
    {
        return 'gemini';
    }

    public static function label(): string
    {
        return 'Google Gemini';
    }

    /** @return list<string> */
    public static function models(): array
    {
        return ModelCatalog::recommended(self::id());
    }

    public function listModels(string $apiKey): array
    {
        try {
            $r = Http::withHeaders(['x-goog-api-key' => $apiKey])->acceptJson()->timeout(20)->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 1000]);
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());
        $models = $r->json('models');
        $out = [];
        foreach (is_array($models) ? $models : [] as $m) {
            $methods = is_array($m) ? ($m['supportedGenerationMethods'] ?? null) : null;
            if (is_array($m) && is_string($m['name'] ?? null) && is_array($methods) && in_array('generateContent', $methods, true)) {
                $out[] = preg_replace('#^models/#', '', $m['name']) ?? $m['name'];
            }
        }
        if ($out === []) {
            throw new RuntimeException("L'elenco dei modelli non è nel formato atteso.");
        }

        return $out;
    }

    public function complete(string $apiKey, string $model, string $system, string $user, bool $json = true): string
    {
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
        ];
        if ($json) {
            $body['generationConfig'] = ['responseMimeType' => 'application/json'];
        }
        try {
            $r = Http::withHeaders(['x-goog-api-key' => $apiKey])->acceptJson()->timeout(120)
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent', $body);
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());
        $text = $r->json('candidates.0.content.parts.0.text');
        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('Il fornitore ha risposto in un formato inatteso.');
        }

        return $text;
    }
}
