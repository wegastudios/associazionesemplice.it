<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Quote associative ancora da incassare, per la partita doppia (decisione del titolare 4/12/2026: chi ha presenze
 * nell'anno senza la tessera di quell'anno deve pagarla). Solo lettura.
 */
interface DuesReceivables
{
    /**
     * Tra le persone date, i soci (non fondatori, non usciti né anonimizzati) senza tessera valida per l'anno della
     * tessera $label, con la quota del loro livello (o quella di partenza; 0 se non c'è).
     *
     * @param  list<string>  $personIds
     * @return list<array{person_id: string, name: string, cents: int}>
     */
    public function unpaid(array $personIds, string $label): array;

    /**
     * L'incasso con cui la persona ha pagato la tessera dell'anno $label, per ogni coppia: chiave «persona|anno».
     * Mancano le coppie senza tessera pagata (o pagata e poi annullata).
     *
     * @param  list<array{person: string, label: string}>  $pairs
     * @return array<string, string>
     */
    public function payments(array $pairs): array;

    /**
     * Nome e cognome per i dettagli delle scritture.
     *
     * @param  list<string>  $personIds
     * @return array<string, string>
     */
    public function names(array $personIds): array;
}
