<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Contracts;

use DateTimeImmutable;

/**
 * Ingresso con il QR delle prenotazioni di una risorsa (dal plugin, Resources::check_in): la pagina «Ingresso» delle
 * attività riconosce il codice e lo passa qui. Valido dalla mezz'ora prima dell'inizio alla fine, una volta sola.
 *
 * @phpstan-type Entry array{booking_id: string, person_id: string, person: string, activity_id: string, activity: string, date: string, start: string|null, end: string|null, location: string|null, valid: bool, reason: string|null, entered: bool}
 */
interface ResourceEntries
{
    /**
     * @return Entry
     *
     * @throws ResourceError codice non valido o prenotazione sconosciuta
     */
    public function lookup(string $code, ?DateTimeImmutable $now = null): array;

    /**
     * Registra l'ingresso (o lo toglie, $undo) e restituisce la prenotazione aggiornata.
     *
     * @return Entry
     *
     * @throws ResourceError
     */
    public function register(string $code, bool $undo, ?string $userId, ?DateTimeImmutable $now = null): array;
}
