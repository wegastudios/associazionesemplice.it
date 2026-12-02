<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Contracts;

/** Limiti di un'associazione ricavati dalla versione del piano e dagli addon (CONTRATTO_PORTALE.md §3.2). */
interface PlanLimits
{
    /**
     * Un addon con `version` si legge da quella versione (anche non più in vendita: è la foto del cliente); senza, da
     * quella in vendita. In `addons` torna l'elenco con la versione usata per ciascuno.
     *
     * @param  list<array{code: string, qty: int, version?: int|null}>  $addons
     * @return array{operators: int, storage_gb: int, packages: array<string, array<string, mixed>>, members_limit: int|null, addons: list<array{code: string, qty: int, version: int}>}
     *
     * @throws UnknownPlan
     * @throws UnknownAddon
     * @throws AddonNotAllowed
     */
    public function resolve(string $plan, int $version, array $addons, int $members): array;
}
