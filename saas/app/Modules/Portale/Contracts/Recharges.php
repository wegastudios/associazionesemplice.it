<?php

declare(strict_types=1);

namespace App\Modules\Portale\Contracts;

/**
 * Ricariche comprate da un'associazione per un add-on (fatture elettroniche, SMS, rigenerazioni del sito): righe
 * `recharge` dell'abbonamento v3, valide 12 mesi dall'acquisto, finché l'add-on c'è (risposta dei consulenti del 2/12/2026).
 * Si consuma prima la quota del periodo, poi le ricariche dalla più vecchia: il modulo sa quante unità ha usato oltre la
 * quota, questo contratto dice come si distribuiscono e quante ne restano.
 *
 * @phpstan-type RechargeLeft array{id: string, qty: int, used: int, left: int, ends_on: string}
 */
interface Recharges
{
    /** Codici `for` ammessi. */
    public const FOR = ['einvoice', 'communications', 'site'];

    /**
     * Le ricariche valide oggi per quell'add-on, dalla più vecchia, con le unità già usate e quelle rimaste, dato quanto il
     * modulo ha consumato oltre la quota nel periodo delle ricariche. Senza l'add-on (tolto) nessuna ricarica vale.
     *
     * @return list<RechargeLeft>
     */
    public function allocate(string $orgId, string $for, int $usedOverQuota): array;

    /** Unità di ricarica ancora disponibili: 0 se non ce ne sono (il modulo blocca oltre la quota). */
    public function left(string $orgId, string $for, int $usedOverQuota): int;
}
