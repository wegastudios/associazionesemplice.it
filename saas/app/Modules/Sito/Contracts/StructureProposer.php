<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

use App\Modules\Sito\Spec\Profile;
use RuntimeException;

/**
 * Chi propone lo schema del sito (quali blocchi in quali pagine, senza testi). Il fornitore AI sta dietro questa
 * interfaccia; l'uscita passa SEMPRE da StructurePlanner, che la ripulisce e la riporta alle pagine ammesse.
 *
 * @phpstan-type Proposal array{name: string, summary: string, pages: list<array{slug: string, title: string, sections: list<array{type: string, variant: int}>}>}
 */
interface StructureProposer
{
    /**
     * Fino a cinque proposte diverse tra loro.
     *
     * @param  array<string, string>  $brief  risposte del questionario
     * @param  array{chosen: array<string, mixed>, note: string}|null  $feedback  la preferita del giro scorso e cosa cambiare
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException se il fornitore non risponde o l'uscita è inutilizzabile
     */
    public function propose(Profile $profile, string $orgName, array $brief, ?array $feedback): array;
}
