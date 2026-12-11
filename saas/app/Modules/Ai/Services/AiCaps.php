<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Models\AiUsage;

/**
 * Tetti tecnici mensili antiabuso per scopo (configurazione saas.ai.caps): non si pagano e si azzerano ogni mese.
 * Il consumo è atomico (un solo UPDATE condizionato) e si restituisce se il fornitore sbaglia.
 */
final readonly class AiCaps
{
    public const KEEP_MONTHS = 12;

    /** Il tetto mensile dello scopo. */
    public static function cap(string $purpose): int
    {
        $cap = config("saas.ai.caps.{$purpose}");

        return is_int($cap) ? max(0, $cap) : 0;
    }

    /** Quante richieste dello scopo sono state usate questo mese. */
    public function used(string $purpose): int
    {
        $used = AiUsage::query()->where('month', self::month())->where('purpose', $purpose)->value('used');

        return is_numeric($used) ? (int) $used : 0;
    }

    /** Toglie una richiesta dal tetto; false se è finito. */
    public function take(string $purpose): bool
    {
        AiUsage::query()->firstOrCreate(['month' => self::month(), 'purpose' => $purpose], ['used' => 0]);

        return AiUsage::query()->where('month', self::month())->where('purpose', $purpose)->where('used', '<', self::cap($purpose))->increment('used') === 1;
    }

    public function giveBack(string $purpose): void
    {
        AiUsage::query()->where('month', self::month())->where('purpose', $purpose)->where('used', '>', 0)->decrement('used');
    }

    /** Toglie i conteggi dei mesi più vecchi di 12 (decisione del titolare del 10/12/2026); il mese in corso non si tocca mai. */
    public function purge(): int
    {
        $deleted = AiUsage::query()->where('month', '<', now()->startOfMonth()->subMonths(self::KEEP_MONTHS)->toDateString())->delete();

        return is_int($deleted) ? $deleted : 0;
    }

    private static function month(): string
    {
        return now()->startOfMonth()->toDateString();
    }
}
