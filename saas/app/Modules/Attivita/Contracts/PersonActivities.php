<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/**
 * Lo storico di una persona per la scheda della segreteria (dal PeoplePage del plugin: «Attività e pagamenti», «Eventi e
 * prenotazioni», «Partecipazioni come ospite»): le iscrizioni con la situazione dei contributi mese per mese e le date
 * prenotate, passate e future, con l'ingresso registrato.
 *
 * @phpstan-type PersonCourse array{activity_id: string, name: string, kind: string, year: string, from: string, to: string|null, archived: bool, due: int, paid: int, regular: bool, months: list<array{month: string, due: int, paid: int, state: string}>}
 * @phpstan-type PersonBooking array{activity_id: string, name: string, date: string, start: string|null, fee: int, state: string}
 */
interface PersonActivities
{
    /** @return array{courses: list<PersonCourse>, bookings: list<PersonBooking>} */
    public function history(string $personId): array;
}
