<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Chi ha diritto di voto nell'associazione corrente a una data (per le assemblee: numero legale e deleghe). È la stessa
 * regola del conteggio per il RUNTS: soci in regola quel giorno (tessera valida o fondatori, non sospesi, usciti,
 * anonimizzati o cancellati), di un tipo che vota e di un livello che vota; le persone fisiche solo se maggiorenni,
 * gli enti soci sempre.
 */
interface VotingMembers
{
    /**
     * @return list<string> gli id, senza ordine garantito
     */
    public function ids(?string $date = null): array;

    public function isVoter(string $personId, ?string $date = null): bool;
}
