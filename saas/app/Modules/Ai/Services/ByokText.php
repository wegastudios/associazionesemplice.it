<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use InvalidArgumentException;
use RuntimeException;

/**
 * Testo con la chiave dell'associazione. Il tetto tecnico mensile per scopo è antiabuso (AiCaps): non si paga, si azzera
 * ogni mese, e si restituisce se il fornitore sbaglia.
 *
 * Punto d'innesto per un fornitore nostro (deciso più avanti dal titolare): un'altra implementazione di TextGeneration.
 */
final readonly class ByokText implements TextGeneration
{
    public function __construct(private AddOns $addOns, private AiKeys $keys, private AiCaps $caps) {}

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
        if (! $this->caps->take($purpose)) {
            $cap = AiCaps::cap($purpose);
            throw new AiError("Hai raggiunto il limite tecnico di {$cap} richieste al mese con la tua chiave: si azzera il mese prossimo.");
        }
        try {
            return $current['provider']->complete($current['key'], $current['model'], $system, $user, $json);
        } catch (RuntimeException $e) {
            $this->caps->giveBack($purpose);

            throw new AiError($e->getMessage(), 0, $e);
        }
    }
}
