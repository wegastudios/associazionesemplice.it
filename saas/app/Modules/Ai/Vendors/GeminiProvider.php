<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use App\Modules\Ai\Services\ModelCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;

final class GeminiProvider implements AiProvider, ImageProvider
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

    public function listModels(#[SensitiveParameter] string $apiKey): array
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

    public function complete(#[SensitiveParameter] string $apiKey, string $model, string $system, string $user, bool $json = true): string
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
        $text = '';
        $parts = $r->json('candidates.0.content.parts');
        foreach (is_array($parts) ? $parts : [] as $part) {
            // Le parti «thought» sono il ragionamento, non la risposta.
            if (is_array($part) && ($part['thought'] ?? false) !== true && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }
        if (trim($text) === '') {
            throw new RuntimeException('Il fornitore ha risposto in un formato inatteso.');
        }

        return $text;
    }

    public function generateImage(#[SensitiveParameter] string $apiKey, string $model, string $prompt): array
    {
        try {
            $r = Http::withHeaders(['x-goog-api-key' => $apiKey])->acceptJson()->timeout(180)
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent', [
                    'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                    'generationConfig' => ['responseModalities' => ['IMAGE']],
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());
        $parts = $r->json('candidates.0.content.parts');
        foreach (is_array($parts) ? $parts : [] as $part) {
            $inline = is_array($part) ? ($part['inlineData'] ?? $part['inline_data'] ?? null) : null;
            $data = is_array($inline) ? ($inline['data'] ?? null) : null;
            $mime = is_array($inline) ? ($inline['mimeType'] ?? $inline['mime_type'] ?? 'image/png') : 'image/png';
            $bytes = is_string($data) ? base64_decode($data, true) : false;
            if ($bytes !== false && $bytes !== '' && is_string($mime)) {
                return ['bytes' => $bytes, 'mime' => $mime];
            }
        }

        throw new RuntimeException('Il fornitore non ha prodotto un\'immagine.');
    }
}
