<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Contracts;

/**
 * Le risorse viste dall'area soci: solo quelle a ore o a giornata delle tipologie che il pacchetto ha in versione Web.
 * Il socio vede le fasce libere di un giorno, prenota per sé (o per un figlio), annulla le sue prenotazioni future non
 * pagate. Errori per il socio come ResourceError.
 *
 * @phpstan-type MemberResource array{id: string, name: string, typology: string, typology_label: string, description: string|null, fee: int, nonmember_fee: int|null, max_slots: int, guests_max: int, credit_cost: int}
 * @phpstan-type MemberSlot array{start: string, end: string, free: bool, past: bool, price: int}
 * @phpstan-type MemberSeasonal array{id: string, name: string, description: string|null, fee: int, free: bool, holds: bool, position: int|null}
 * @phpstan-type MemberReservation array{id: string, resource: string, starts_at: string, ends_at: string|null, fee: int, paid: int, credits_paid: int, cancellable: bool, ticket: bool}
 */
interface MemberResources
{
    /** @return list<MemberResource> */
    public function available(): array;

    /** @return list<MemberSlot> le fasce di un giorno (vuoto per le risorse a giornata) */
    public function slots(string $resourceId, string $date): array;

    /** @return bool la risorsa a giornata è libera quel giorno */
    public function dayFree(string $resourceId, string $date): bool;

    /** @param  array{date: string, start?: string, units?: int, guests?: list<string>}  $in */
    public function book(string $resourceId, string $personId, array $in): string;

    /**
     * Le prenotazioni future (o in corso) di queste persone.
     *
     * @param  list<string>  $personIds
     * @return list<MemberReservation>
     */
    public function mine(array $personIds): array;

    public function cancel(string $reservationId, string $personId): void;

    /**
     * Il QR d'ingresso di una prenotazione del socio, se la risorsa ha l'ingresso con il QR e la prenotazione non è finita.
     *
     * @return array{resource: string, starts_at: string, ends_at: string|null, code: string, svg: string}
     *
     * @throws ResourceError
     */
    public function ticket(string $reservationId, string $personId): array;

    /**
     * Paga nella moneta interna una prenotazione appena fatta («Prenota e paga in …»): se il pagamento non riesce la
     * prenotazione si annulla. Restituisce le unità spese. Errori come ResourceError.
     */
    public function payNewWithCredits(string $reservationId, string $personId): int;

    /**
     * Le risorse assegnate a stagione (posto barca, armadietto) del pacchetto in versione Web, per il socio: se ora è libera,
     * se la ha già, la sua posizione in lista d'attesa (dal plugin, ResourcesFront::do_wait).
     *
     * @return list<MemberSeasonal>
     */
    public function seasonal(string $personId): array;

    /** Il socio chiede la risorsa stagionale: entra in lista d'attesa (la segreteria assegna). Restituisce il messaggio da mostrare. */
    public function waitlistJoin(string $resourceId, string $personId): string;

    public function waitlistLeave(string $resourceId, string $personId): void;
}
