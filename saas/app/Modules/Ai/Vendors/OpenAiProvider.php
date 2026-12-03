<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

final class OpenAiProvider extends ChatCompletionsProvider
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
        return ['gpt-4o-mini', 'gpt-4o', 'gpt-4.1-mini', 'gpt-4.1'];
    }

    protected function url(): string
    {
        return 'https://api.openai.com/v1/chat/completions';
    }
}
