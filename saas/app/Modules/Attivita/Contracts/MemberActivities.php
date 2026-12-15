<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/**
 * Le attività viste dall'area soci: le iscrizioni con la situazione dei contributi, le prossime date degli eventi con
 * prenotazioni, la prenotazione e l'annullamento da parte del socio (al contributo normale, da pagare in segreteria
 * o online quando ci sarà). Errori per il socio come ActivityError.
 *
 * @phpstan-type MemberEvent array{session_id: string, activity_id: string, activity: string, date: string, end_date: string|null, ongoing: bool, closed: bool, start: string|null, end: string|null, location: string|null, capacity: int|null, slotted: bool, free: int|null, booking_id: string|null, waiting: bool, fee: int, paid: int, by_other: bool, owed_by_another: bool, cancellable: bool, transferable: bool, cancel_note: string|null, ticket: bool, moves: list<array{id: string, date: string, end_date: string|null, start: string|null}>}
 */
interface MemberActivities
{
    /**
     * @param  list<string>  $personIds
     * @return list<array{person_id: string, activity: string, kind: string, from: string, to: string|null, due: int, paid: int, regular: bool}>
     */
    public function enrollments(array $personIds): array;

    /**
     * Le date dei prossimi 60 giorni, con la prenotazione della persona se c'è.
     *
     * @return list<MemberEvent>
     */
    public function upcoming(string $personId): array;

    /**
     * Il calendario (.ics) della persona: le date prenotate e le lezioni dei corsi con il suo turno, nei prossimi 60 giorni.
     */
    public function calendar(string $personId): string;

    public function book(string $sessionId, string $personId): void;

    /**
     * Il socio annulla la sua prenotazione, fino al giorno prima.
     *
     * @return list<string> chi è entrato dalla lista d'attesa
     */
    public function cancel(string $bookingId, string $personId): array;

    /**
     * Il socio sposta la sua prenotazione su un'altra data o un altro turno dello stesso evento (fino al giorno prima).
     *
     * @return list<string> chi è entrato dalla lista d'attesa
     */
    public function move(string $bookingId, string $personId, string $toSessionId): array;

    public function joinWaitlist(string $sessionId, string $personId): void;

    /** L'altro socio si toglie da una prenotazione fatta per lui (fino all'inizio). */
    public function decline(string $bookingId, string $personId): void;

    /** L'altro socio conferma la prenotazione fatta per lui: diventa sua, il contributo resta a chi l'ha fatta. */
    public function confirmForMe(string $bookingId, string $personId): void;

    /** Chi ha prenotato per un altro socio annulla, finché l'altro non ha confermato. */
    public function cancelForOther(string $bookingId, string $bookerId): void;

    /**
     * Prenotazioni future fatte per altri soci e non ancora confermate.
     *
     * @return list<array{booking_id: string, activity: string, date: string, start: string|null, who: string, fee: int}>
     */
    public function bookedForOthers(string $bookerId): array;

    /**
     * Il biglietto QR di una prenotazione del socio (solo se l'evento lo prevede, la prenotazione è sua e valida e la data non è passata).
     *
     * @return array{activity: string, date: string, end_date: string|null, start: string|null, end: string|null, location: string|null, code: string, svg: string}
     *
     * @throws ActivityError
     */
    public function ticket(string $bookingId, string $personId): array;
}
