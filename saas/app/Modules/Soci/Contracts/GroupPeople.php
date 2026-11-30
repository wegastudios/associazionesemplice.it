<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Persone per le prenotazioni e le iscrizioni fatte da un socio per altri (dal plugin: other_member_base, add_guest_checked):
 * l'altro socio adulto riconosciuto da cognome e numero di tessera, gli ospiti creati al volo, l'opzione «Altri soci possono
 * prenotarmi agli eventi e iscrivermi ai corsi».
 */
interface GroupPeople
{
    /**
     * L'altro socio adulto, se tutte le condizioni valgono: cognome uguale (senza badare a maiuscole e accenti), non chi
     * prenota, socio con la tessera valida in $date, non ha spento l'opzione, maggiorenne, con un'email valida. Altrimenti
     * null, sempre senza dire perché.
     *
     * @return array{id: string, name: string, email: string, card: string}|null
     */
    public function otherMember(string $lastName, string $card, string $actorId, string $date): ?array;

    /**
     * Controlli su un ospite nuovo prima di crearlo: nome, cognome e cellulare obbligatori e validi, non già tra gli ospiti
     * di chi lo aggiunge (stesso cellulare o stesso nome e cognome).
     *
     * @return list<string>
     */
    public function guestErrors(string $hostId, string $first, string $last, string $phone): array;

    /** Crea l'ospite di $hostId (errori come PeopleError) e ne restituisce l'identificativo. */
    public function createGuest(string $hostId, string $first, string $last, string $phone, ?string $email): string;

    public function bookableByOthers(string $personId): bool;

    public function setBookableByOthers(string $personId, bool $allowed): void;

    /** Il numero di tessera (per «socio con tessera n. …»), o null. */
    public function cardOf(string $personId): ?string;

    /**
     * Gli ospiti di $hostId (per sceglierli nel modulo): id e nome.
     *
     * @return list<array{id: string, name: string}>
     */
    public function guestsOf(string $hostId): array;
}
