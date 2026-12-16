<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SensitiveParameter;

/** Base dei fornitori con l'API «chat completions» (OpenAI, Mistral). */
abstract class ChatCompletionsProvider implements AiProvider
{
    abstract protected function url(): string;

    abstract protected function modelsUrl(): string;

    public function listModels(#[SensitiveParameter] string $apiKey): array
    {
        try {
            $r = Http::withToken($apiKey)->acceptJson()->timeout(20)->get($this->modelsUrl());
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());

        return Failures::ids($r->json('data'), 'id');
    }

    public function complete(#[SensitiveParameter] string $apiKey, string $model, string $system, string $user, bool $json = true): string
    {
        $body = ['model' => $model, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
        if ($json) {
            $body['response_format'] = ['type' => 'json_object'];
        }
        try {
            $r = Http::withToken($apiKey)->acceptJson()->timeout(240)->post($this->url(), $body);
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());
        $refusal = $r->json('choices.0.message.refusal');
        $finish = $r->json('choices.0.finish_reason');
        if ($finish === 'content_filter' || (is_string($refusal) && $refusal !== '')) {
            throw Failures::refused();
        }
        if ($finish === 'length' || $finish === 'model_length') {
            throw Failures::incomplete();
        }

        // Una stringa, oppure (Mistral quando ragiona) un elenco di blocchi.
        return Failures::text($r->json('choices.0.message.content'));
    }
}
