<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use App\Modules\Ai\Services\ModelCatalog;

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
        return ModelCatalog::recommended(self::id());
    }

    protected function url(): string
    {
        return 'https://api.mistral.ai/v1/chat/completions';
    }

    protected function modelsUrl(): string
    {
        return 'https://api.mistral.ai/v1/models';
    }
}
