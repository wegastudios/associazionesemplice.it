<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/**
 * Prenotazione di una data per più persone dall'area soci: riepilogo, poi conferma (tutti o nessuno). Vedi
 * Attivita\Services\GroupBookingService.
 *
 * @phpstan-type Selection array{me: bool, people: list<string>, new_guests: list<array{first: string, last: string, phone: string, email: string}>, others: list<array{last: string, card: string}>}
 */
interface GroupBookings
{
    public const MAX = 10;

    /**
     * @param  Selection  $sel
     * @return array{lines: list<array{label: string, cents: int}>, total: int}
     */
    public function preview(string $sessionId, string $actorId, array $sel, string $ip): array;

    /**
     * @param  Selection  $sel
     * @return int persone prenotate
     */
    public function confirm(string $sessionId, string $actorId, array $sel, string $ip, int $expectedTotal): int;

    /**
     * «Cedi il posto»: la prenotazione di $personId (la scheda aperta) passa a una persona sola, scelta tra le proprie schede e i
     * propri ospiti, un ospite nuovo o un altro socio (cognome e numero di tessera). Fino all'inizio dell'evento.
     *
     * @param  Selection  $sel
     * @return int quanto resta da pagare per il posto, in centesimi
     *
     * @throws ActivityError
     */
    public function transfer(string $bookingId, string $personId, string $actorId, array $sel, string $ip): int;
}
