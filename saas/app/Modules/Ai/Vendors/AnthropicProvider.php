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
            $r = Http::withHeaders(['x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01'])->acceptJson()->timeout(240)
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model,
                    // I modelli recenti ragionano prima di rispondere e il ragionamento conta nel limite: serve spazio anche alla prova.
                    'max_tokens' => $json ? 32000 : 1024,
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $user]],
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Il fornitore non risponde.');
        }
        Failures::check($r->status());
        $stop = $r->json('stop_reason');
        if ($stop === 'max_tokens') {
            throw new RuntimeException('La risposta del fornitore era troppo lunga ed è arrivata incompleta.');
        }
        if ($stop === 'refusal') {
            throw new RuntimeException('Il fornitore ha rifiutato questa richiesta.');
        }
        $text = self::text($r->json('content'));
        if (trim($text) === '') {
            throw new RuntimeException('Il fornitore ha risposto in un formato inatteso.');
        }

        return $text;
    }

    /** Il testo della risposta: i blocchi si riconoscono dal tipo, perché prima del testo può esserci il ragionamento. */
    private static function text(mixed $blocks): string
    {
        $text = '';
        foreach (is_array($blocks) ? $blocks : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return $text;
    }
}
