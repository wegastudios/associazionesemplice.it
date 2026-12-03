<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

/** I fornitori ammessi per l'AI con la propria chiave. */
final class Providers
{
    /** @return array<string, class-string<AiProvider>> */
    public static function all(): array
    {
        return [
            OpenAiProvider::id() => OpenAiProvider::class,
            AnthropicProvider::id() => AnthropicProvider::class,
            GeminiProvider::id() => GeminiProvider::class,
            MistralProvider::id() => MistralProvider::class,
        ];
    }

    public static function make(string $id): ?AiProvider
    {
        $class = self::all()[$id] ?? null;

        return $class === null ? null : new $class;
    }
}
