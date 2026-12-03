<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use App\Modules\Ai\Services\ModelCatalog;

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
}
