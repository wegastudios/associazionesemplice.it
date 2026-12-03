<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Ai\Models\AiUsage;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use InvalidArgumentException;
use RuntimeException;

/**
 * Testo con la chiave dell'associazione. Il tetto tecnico mensile per scopo è antiabuso: non si paga, si azzera ogni mese.
 * Il consumo è atomico (un solo UPDATE condizionato) e si restituisce se il fornitore sbaglia.
 *
 * Punto d'innesto per un fornitore nostro (deciso più avanti dal titolare): un'altra implementazione di TextGeneration.
 */
final readonly class ByokText implements TextGeneration
{
    public function __construct(private AddOns $addOns, private AiKeys $keys) {}

    public function available(): bool
    {
        return $this->addOns->enabled(Feature::AiByok) && $this->keys->current() !== null;
    }

    public function complete(string $purpose, string $system, string $user, bool $json = true): string
    {
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new InvalidArgumentException("Scopo dell'AI sconosciuto: {$purpose}.");
        }
        $current = $this->addOns->enabled(Feature::AiByok) ? $this->keys->current() : null;
        if ($current === null) {
            throw new AiError('Per usare l\'AI imposta il fornitore e la tua chiave in «AI con la tua chiave».');
        }
        $cap = self::cap($purpose);
        if (! $this->take($purpose, $cap)) {
            throw new AiError("Hai raggiunto il limite tecnico di {$cap} richieste al mese con la tua chiave: si azzera il mese prossimo.");
        }
        try {
            return $current['provider']->complete($current['key'], $current['model'], $system, $user, $json);
        } catch (RuntimeException $e) {
            $this->giveBack($purpose);

            throw new AiError($e->getMessage(), 0, $e);
        }
    }

    /** Il tetto mensile dello scopo (configurazione saas.ai.caps). */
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

    private function take(string $purpose, int $cap): bool
    {
        AiUsage::query()->firstOrCreate(['month' => self::month(), 'purpose' => $purpose], ['used' => 0]);

        return AiUsage::query()->where('month', self::month())->where('purpose', $purpose)->where('used', '<', $cap)->increment('used') === 1;
    }

    private function giveBack(string $purpose): void
    {
        AiUsage::query()->where('month', self::month())->where('purpose', $purpose)->where('used', '>', 0)->decrement('used');
    }

    private static function month(): string
    {
        return now()->startOfMonth()->toDateString();
    }
}
