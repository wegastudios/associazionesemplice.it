<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Chi ha diritto di voto in assemblea e nelle votazioni dei soci, a una data (di partenza oggi). Solo lettura.
 *
 * Ha diritto di voto chi oggi è un socio in regola (tessera valida o fondatore, non sospeso, non uscito, non
 * anonimizzato né cancellato), di un tipo che vota ({@see MemberType::hasVotingRights()}), con un livello che vota, e
 * maggiorenne alla data (un ente non ha età). Tutori e ospiti non votano.
 */
interface VotingMembers
{
    /** @return list<string> gli id delle persone con diritto di voto */
    public function ids(?string $date = null): array;

    public function isVoter(string $personId, ?string $date = null): bool;
}
