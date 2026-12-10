<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Soci\Contracts\PersonDeletionCheck;

/** Prima di eliminare una persona (dal plugin, Privacy::blocker): niente beni ancora in prestito. */
final readonly class InventoryDeletionBlocks implements PersonDeletionCheck
{
    public const OPEN_LOANS = 'Ha dei beni in prestito: registra prima il rientro.';

    public function __construct(private InventoryService $inventory) {}

    public function blockers(string $personId): array
    {
        return $this->inventory->openLoansOf($personId) > 0 ? [self::OPEN_LOANS] : [];
    }
}
