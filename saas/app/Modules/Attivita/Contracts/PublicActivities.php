<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

use DateTimeInterface;

/**
 * Corsi ed eventi da mostrare sul sito dell'associazione corrente (add-on Sito). Solo le attività con la scelta «sul
 * sito» accesa e non archiviate. Mai dati di persone (né iscritti né istruttore), mai le note interne: solo ciò che
 * l'associazione ha scritto per il pubblico.
 *
 * Attività: id, nome, tipo (course, event, recurring), descrizione pubblica (o null), luogo, prezzo in centesimi (soci) e
 * per i non soci (o null), giorni della settimana (1 = lunedì) per i corsi, dal/al (Y-m-d o null), locandina sì/no,
 * aggiornata_il (ISO 8601) e le prossime date: giorno, ora di inizio e di fine (HH:MM o null), luogo, posti liberi (null =
 * senza limite).
 *
 * @phpstan-type PublicSession array{date: string, start: string|null, end: string|null, location: string|null, free_seats: int|null}
 * @phpstan-type PublicActivity array{id: string, name: string, kind: string, description: string|null, location: string|null, price_cents: int, guest_price_cents: int|null, weekdays: list<int>, starts_on: string|null, ends_on: string|null, has_poster: bool, updated_at: string, sessions: list<PublicSession>}
 */
interface PublicActivities
{
    /** Quante date future al massimo per attività. */
    public const MAX_SESSIONS = 30;

    /**
     * Le attività sul sito, con le date da oggi in avanti (le annullate no).
     *
     * @return list<PublicActivity>
     */
    public function all(): array;

    /**
     * La locandina: contenuto e tipo (image/jpeg, image/png o image/webp), o null se non c'è o l'attività non è sul sito.
     * Il sito la copia nei suoi file pubblici (togliendo i dati EXIF).
     *
     * @return array{bytes: string, mime: string}|null
     */
    public function poster(string $activityId): ?array;

    /**
     * Le attività sul sito (o appena tolte dal sito) cambiate dopo quel momento, comprese date, posti e locandina: per
     * rigenerare solo le pagine toccate.
     *
     * @return list<string>
     */
    public function changedSince(DateTimeInterface $since): array;
}
