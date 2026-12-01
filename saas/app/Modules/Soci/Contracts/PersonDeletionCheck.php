<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Un controllo prima di eliminare una persona, fornito dal modulo che conosce il dato (dal plugin, Privacy::blocker):
 * corsi aperti, prenotazioni future, prenotazioni fatte per altri. I moduli lo registrano con il tag
 * PersonDeletionCheck::TAG; l'eliminazione si ferma se almeno uno restituisce un motivo.
 */
interface PersonDeletionCheck
{
    public const TAG = 'saas.person-deletion-check';

    /** @return list<string> i motivi per cui la persona non si può eliminare ora, con il testo da mostrare (vuoto = si può) */
    public function blockers(string $personId): array;
}
