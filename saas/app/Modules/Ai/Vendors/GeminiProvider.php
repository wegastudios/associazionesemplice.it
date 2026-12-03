<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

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
        return ['gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash'];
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
