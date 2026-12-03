<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Models\AiKey;
use App\Modules\Ai\Models\AiQuestion;
use App\Modules\Ai\Models\AiUsage;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;

/** I dati dell'AI con la propria chiave, per quando la voce viene tolta: chiave, contatori e cronologia delle domande. */
final readonly class AiAddOnData implements AddOnData
{
    public function feature(): Feature
    {
        return Feature::AiByok;
    }

    public function count(): int
    {
        return AiKey::query()->count() + AiQuestion::query()->count();
    }

    public function purge(): int
    {
        $total = 0;
        foreach ([AiQuestion::query()->delete(), AiUsage::query()->delete(), AiKey::query()->delete()] as $deleted) {
            $total += is_int($deleted) ? $deleted : 0;
        }

        return $total;
    }
}
