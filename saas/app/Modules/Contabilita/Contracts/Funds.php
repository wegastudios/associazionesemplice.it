<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * Fondi per i rimborsi ai volontari (passo E1). Lo usano gli altri moduli per accantonare la quota del referente e per
 * riprenderla (lezioni annullate, cancellazioni). Con i fondi spenti (SAAS_FUNDS) i saldi per la disponibilità sono zero.
 */
interface Funds
{
    public function enabled(): bool;

    /** Il fondo aperto dell'attività, creato alla prima quota («Rimborso <Nome Cognome> — <attività>»). */
    public function openFor(string $activityId, string $name, ?string $personId): string;

    /** Il fondo aperto dell'attività, se c'è (senza crearlo). */
    public function openId(string $activityId): ?string;

    /** Attività annullata: il residuo del suo fondo si libera oggi e il fondo a zero si chiude. @return int i centesimi liberati */
    public function releaseRest(string $activityId, string $activityName): int;

    /** Accantona $cents nel fondo alla data (anno fiscale aperto). Con $txId la quota sparisce se l'incasso si storna. */
    public function shareToFund(string $fundId, int $cents, string $date, ?string $txId, string $note): ?string;

    /**
     * La data dell'accantonamento di un incasso del $date con competenza nel mese $month («AAAA-MM»): con la regola dei
     * fondi accesa e un mese che viene dopo quello dell'incasso, il primo giorno di quel mese; altrimenti $date.
     */
    public function shareDate(string $date, ?string $month): string;

    /** Accantona moneta interna nel fondo (mesi di corso pagati in moneta, passo E6): non entra nei saldi in euro. */
    public function shareCoins(string $fundId, int $coins, string $date, string $note): ?string;

    /**
     * Moneta a fine anno sociale (AssoCrediti, «la moneta non usata scade»): in ogni fondo la parte in moneta che c'era alla
     * fine dell'anno ($yearEnd, «AAAA-MM-GG»), mai più di quella di adesso, scade con una voce alla data $date; una volta per
     * fondo e anno ($note, «Scaduti a fine anno sociale <anno>»). Gli euro non si toccano, niente prima nota.
     *
     * @return int le voci scritte
     */
    public function expireCoins(string $yearEnd, string $date, string $note): int;

    /** Riprende fino a $coins unità di moneta dal fondo aperto, mai oltre quelle che ci sono. */
    public function takeBackCoins(string $fundId, int $coins, string $date, string $note): int;

    /** Riprende fino a $cents dal fondo aperto, mai oltre il saldo. Restituisce quanto ripreso (0 se il fondo è chiuso). */
    public function takeBack(string $fundId, int $cents, string $date, string $note): int;

    /**
     * Le quote accantonate sugli incassi indicati, per fondo (per riprenderle a una cancellazione o a una lezione annullata).
     *
     * @param  list<string>  $txIds
     * @return array<string, int> fondo => centesimi
     */
    public function sharesOf(array $txIds): array;

    /** Il fondo di una voce (per la moneta di un mese pagato in moneta). */
    public function fundOfEntry(string $entryId): ?string;

    /** Saldo in euro del fondo (centesimi). */
    public function balance(string $fundId): int;

    /** Somma dei saldi dei fondi aperti (si toglie dalla disponibilità reale). */
    public function total(): int;

    /**
     * I fondi aperti con il saldo, per sceglierne uno (risorse con fondo, passo E7).
     *
     * @return list<array{id: string, name: string, cents: int}>
     */
    public function openList(): array;

    /** Fondo nuovo senza attività, con il nome dato (risorse con fondo). */
    public function createNamed(string $name): string;

    public function isOpen(string $fundId): bool;
}
