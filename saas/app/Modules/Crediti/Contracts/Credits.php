<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Contracts;

/**
 * Moneta interna dell'associazione (AssoCrediti): saldi dei soci, spese, restituzioni e rettifiche. Il saldo è sempre la somma
 * dei movimenti. Ogni scrittura prende il blocco della persona: due spese insieme non portano il saldo sotto zero. Vedi
 * Crediti\Services\CreditService.
 */
interface Credits
{
    /** Il massimo per un movimento o per un pacchetto. */
    public const MAX = 100000;

    /** La funzione è accesa per l'associazione corrente (interruttore della piattaforma e pacchetto area soci)? */
    public function enabled(): bool;

    public function coinName(): CoinName;

    public function balance(string $personId): int;

    /** Toglie $credits dal saldo (mai sotto zero) e restituisce l'id del movimento. @throws CreditError */
    public function spend(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string;

    /** Rimette $credits sul saldo (chi chiama garantisce di non restituire più di quanto speso). @throws CreditError */
    public function refund(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string;

    /** Aggiunge $credits comprati (pacchetto). @throws CreditError */
    public function buy(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string;
}
