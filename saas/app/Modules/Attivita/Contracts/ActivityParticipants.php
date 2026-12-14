<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/**
 * Chi partecipa a un'attività dell'associazione corrente, per le comunicazioni (add-on Comunicazioni). Solo lettura,
 * solo identificativi di persona: nomi e recapiti si chiedono a Soci\Contracts\Audiences::people().
 */
interface ActivityParticipants
{
    /**
     * Iscritti al corso nel mese della data (di partenza oggi): iscrizione non cancellata, mese di inizio già arrivato e
     * mese di fine non ancora passato.
     *
     * @return list<string>
     */
    public function enrolled(string $activityId, ?string $date = null): array;

    /**
     * Prenotati (prenotazione non annullata) alle date dell'attività in quel giorno; senza giorno, a tutte le date
     * future, da oggi.
     *
     * @return list<string>
     */
    public function booked(string $activityId, ?string $date = null): array;

    /**
     * Le attività non archiviate di cui la persona è il referente.
     *
     * @return list<array{id: string, name: string, kind: string}>
     */
    public function ledBy(string $personId): array;

    /**
     * Le attività non archiviate con gli iscritti attivi nel mese della data (stessa regola di enrolled()), per chi
     * lavora per attività (es. il tesseramento sportivo degli iscritti a una singola attività). Solo identificativi:
     * nomi e recapiti da Soci. Righe dell'associazione corrente (RLS); il permesso lo controlla chi chiama.
     *
     * @return list<array{id: string, name: string, kind: string, social_year: string, enrolled: list<string>, count: int}>
     */
    public function rosters(?string $date = null): array;

    /**
     * Chi è stato segnato presente ad almeno una lezione tra le due date (incluse), per le quote dei soci ancora da
     * incassare (partita doppia). Solo identificativi; nomi e quote da Soci.
     *
     * @return list<string>
     */
    public function presentIds(string $from, string $to): array;

    /**
     * Sport e discipline delle attività non archiviate a cui ogni persona partecipa (iscrizioni ai corsi ancora in corso e
     * prenotazioni), per il file delle tessere degli enti (come il plugin). Più valori sono uniti con «; »; chi non ne ha
     * non compare.
     *
     * @param  list<string>  $personIds
     * @return array<string, array{sport: string, discipline: string}>
     */
    public function sportsByPerson(array $personIds): array;
}
