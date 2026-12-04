<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/**
 * Iscrizione ai corsi dall'area soci (dal plugin, course_group e do_course_leave): richieste per sé, per i minori, per gli
 * ospiti (anche nuovi) e per altri soci adulti con cognome e numero di tessera, che la segreteria approva. Chi iscrive un
 * altro socio adulto ne paga il primo mese; l'altro socio può ritirarsi. Vedi Attivita\Services\CourseRequestService.
 *
 * @phpstan-type Selection array{me: bool, people: list<string>, new_guests: list<array{first: string, last: string, phone: string, email: string}>, others: list<array{last: string, card: string}>}
 * @phpstan-type Course array{id: string, name: string, fee: string, guest_fee: string, lessons_text: string|null, schedule: string|null, slots: list<array{key: string, label: string, left: int}>|null, weekly: bool, share: bool, people: list<array{id: string, name: string, me: bool, state: string|null, slot: string|null, lessons: list<array{date: string, label: string, mine: string|null, slots: list<array{start: string, end: string, left: int}>}>|null}>}
 */
interface CourseRequests
{
    public const MAX = 10;

    /**
     * I corsi a cui si può chiedere l'iscrizione da questo mese, con la situazione delle persone di chi chiede.
     *
     * @return list<Course>
     */
    public function courses(string $actorId): array;

    /**
     * Invia le richieste: tutte o nessuna. Con $slot (corsi a turno fisso) il turno chiesto per tutte le persone.
     *
     * @param  Selection  $sel
     * @return int richieste inviate
     */
    public function request(string $activityId, string $actorId, array $sel, string $ip, ?string $slot = null): int;

    /**
     * Corsi con il turno da prenotare: prenota, cambia o (con $start null) toglie il turno di una lezione per una persona di chi
     * chiede (lui, i minori di cui è tutore, i suoi ospiti). Restituisce il messaggio di conferma.
     *
     * @throws ActivityError
     */
    public function bookSlot(string $activityId, string $actorId, string $personId, string $date, ?string $start): string;

    /** L'altro socio iscritto da chi paga si ritira: restituisce il messaggio per chi si ritira. */
    public function withdraw(string $activityId, string $personId): string;

    /**
     * Iscrizioni della persona fatte da un altro socio che ne paga il primo mese.
     *
     * @return list<array{activity_id: string, activity: string, month: string, open: bool}>
     */
    public function enrolledByOthers(string $personId): array;

    /**
     * Iscrizioni di altri soci di cui la persona paga qualche mese.
     *
     * @return list<array{activity: string, who: string, month: string}>
     */
    public function paidForOthers(string $payerId): array;
}
