<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

use DateTimeImmutable;

/**
 * Gli eventi gestiti dall'area soci (dal plugin: area volontari, «Ingressi agli eventi»). Li gestiscono il referente
 * dell'evento e i soci dello staff indicati dalla segreteria, senza un accesso da operatore: vedono i prenotati alle date
 * di oggi e registrano gli ingressi; il referente e chi ha «può incassare sul posto» registrano anche l'ingresso di chi
 * arriva senza prenotazione. Solo eventi con le date, non archiviati, e solo per chi è socio. Ogni azione ricontrolla
 * che la persona gestisca quell'evento: se no {@see EventStaffDenied}; le regole non rispettate sono ActivityError.
 *
 * @phpstan-type DeskBooking array{booking_id: string, person_id: string, name: string, type: string, entered: bool, pay: string, pay_state: string}
 * @phpstan-type DeskSession array{session_id: string, activity_id: string, activity: string, start: string|null, end: string|null, location: string|null, capacity: int|null, free: int|null, can_walk_in: bool, bookings: list<DeskBooking>, counts: array{booked: int, present: int, unpaid: int, cancelled: int}}
 * @phpstan-type Desk array{day: string|null, today: bool, sessions: list<DeskSession>, walk_in_people: list<array{id: string, name: string}>, accounts: list<array{id: string, name: string, kind: 'cash'|'pos'}>}
 */
interface EventStaffDesk
{
    /** L'interruttore della funzione (spento: niente voce, niente pagina). */
    public function enabled(): bool;

    /** La persona è referente o staff di almeno un evento con le date non archiviato (e la funzione è accesa). */
    public function manages(string $personId): bool;

    /**
     * Le date di oggi degli eventi che la persona gestisce; se oggi non ce ne sono, il prossimo giorno con date (solo in
     * lettura: gli ingressi si registrano nel giorno della data). Vuoto (day null) se non ce ne sono più.
     *
     * @return Desk
     *
     * @throws EventStaffDenied
     */
    public function desk(string $personId, ?DateTimeImmutable $now = null): array;

    /**
     * Registra (o toglie) l'ingresso di una prenotazione, con la stessa regola dell'ingresso con il biglietto.
     *
     * @return array{person: string, invite: string|null} chi è entrato e, per un ospite da invitare ad associarsi, l'avviso
     *
     * @throws ActivityError
     * @throws EventStaffDenied
     */
    public function checkIn(string $personId, string $bookingId, bool $undo, ?DateTimeImmutable $now = null): array;

    /**
     * Ingresso sul posto di un socio che arriva senza prenotazione: prenotato se c'è posto e ingresso registrato, solo nel
     * giorno della data. Con $accountId (un conto di cassa o POS) incassa subito il contributo, come la cassa all'ingresso
     * del plugin; senza, resta da incassare in segreteria.
     *
     * @return array{person: string, invite: string|null, paid: int}
     *
     * @throws ActivityError
     * @throws EventStaffDenied
     */
    public function walkIn(string $personId, string $sessionId, string $guestId, ?DateTimeImmutable $now = null, ?string $accountId = null): array;

    /**
     * Incassa sul posto quanto resta da pagare di una prenotazione, su un conto di cassa o POS (referente o staff che può
     * incassare, solo nel giorno della data): chi ha pagato e i centesimi incassati.
     *
     * @return array{person: string, paid: int}
     *
     * @throws ActivityError
     * @throws EventStaffDenied
     */
    public function collect(string $personId, string $bookingId, string $accountId, ?DateTimeImmutable $now = null): array;
}
