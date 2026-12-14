<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * Attestazione annuale dei versamenti di una persona (dal Receipts::statement del plugin): tutti gli incassi dell'anno
 * solare pagati da lei o, senza un pagatore diverso, a suo nome, per gruppo (quote, attività, erogazioni liberali). Serve
 * per la dichiarazione dei redditi. Si chiama dentro il contesto dell'associazione; chi chiama controlla che la persona
 * sia visibile a chi chiede (nell'area soci: sé stesso o i figli).
 */
interface AnnualStatements
{
    /** @return list<int> gli anni con almeno un versamento, dal più recente */
    public function years(string $personId): array;

    /**
     * @return array{pdf: string, filename: string, total: int}
     *
     * @throws LedgerError se la persona non c'è o non ha versamenti nell'anno
     */
    public function pdf(string $personId, int $year): array;
}
