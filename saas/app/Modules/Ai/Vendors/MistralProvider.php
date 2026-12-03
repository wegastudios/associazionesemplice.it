<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

final class MistralProvider extends ChatCompletionsProvider
{
    public static function id(): string
    {
        return 'mistral';
    }

    public static function label(): string
    {
        return 'Mistral';
    }

    /** @return list<string> */
    public static function models(): array
    {
        return ['mistral-small-latest', 'mistral-medium-latest', 'mistral-large-latest'];
    }

    protected function url(): string
    {
        return 'https://api.mistral.ai/v1/chat/completions';
    }
}
