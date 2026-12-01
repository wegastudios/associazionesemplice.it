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

    /**
     * Per l'area soci: saldo, pacchetti in vendita e ultimi movimenti di un socio; null se la funzione è spenta o non è socio.
     *
     * expires_on: con la scadenza a fine anno sociale accesa e un saldo, il giorno («AAAA-MM-GG») in cui finisce l'anno sociale.
     *
     * @return array{plural: string, balance: int, balance_label: string, packs: bool, recent: list<array{date: string, label: string, delta: int}>, expires_on: string|null}|null
     */
    public function summary(string $personId): ?array;

    /**
     * Con «a fine anno sociale la moneta non usata scade»: il giorno («AAAA-MM-GG») in cui la scelta è stata accesa (scadono
     * gli anni sociali che finiscono da quel giorno in poi); null se la moneta resta valida (di partenza).
     */
    public function expirySince(): ?string;

    /** Accredita $credits per un motivo dell'ente (per esempio la quota del fondo di un volontario, passo E6). @throws CreditError */
    public function grant(string $personId, int $credits, string $label): string;

    /** Aggiunge $credits comprati (pacchetto). @throws CreditError */
    public function buy(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string;
}
