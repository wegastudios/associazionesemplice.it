<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Chi chiede un posto dal sito senza essere socio (dal plugin, EventRequests::new_guest): i controlli dei dati del modulo,
 * la scheda già in anagrafica con lo stesso codice fiscale e la registrazione di un ospite senza socio ospitante (via_site).
 *
 * @phpstan-type SiteApplicant array{first_name: string, last_name: string, email: string, phone: string, tax_code: string, birth_date: string, birth_place?: string, address?: string, zip?: string, city?: string, province?: string}
 * @phpstan-type KnownPerson array{id: string, type: string, first_name: string, last_name: string, birth_date: string|null, email: string|null}
 */
interface SiteGuests
{
    /**
     * Controlla i dati del modulo: nome, cognome, email, cellulare, codice fiscale e data di nascita validi, persona maggiorenne
     * (i minorenni li prenota la segreteria). Luogo di nascita, indirizzo, CAP, comune e provincia sono facoltativi: si accorciano e
     * vuoti non danno errore. Restituisce i messaggi da mostrare (vuoto = validi) e i dati ripuliti.
     *
     * @param  array<string, mixed>  $applicant
     * @return array{errors: list<string>, applicant: SiteApplicant}
     */
    public function check(array $applicant): array;

    /**
     * Controlla un'altra persona della richiesta (posto chiesto da chi scrive per lei): nome, cognome, data di nascita e codice
     * fiscale validi, anche se minorenne. I dati ripuliti hanno email e cellulare vuoti.
     *
     * @param  array<array-key, mixed>  $person
     * @return array{valid: bool, minor: bool, applicant: SiteApplicant}
     */
    public function checkCompanion(array $person): array;

    /**
     * La scheda attiva (non eliminata né anonimizzata) con questo codice fiscale, o null.
     *
     * @return KnownPerson|null
     */
    public function byTaxCode(string $taxCode): ?array;

    /**
     * Registra un ospite senza socio ospitante (via_site), con luogo di nascita e indirizzo se ci sono. L'email si mette solo se
     * nessun'altra persona la usa.
     * La presa visione dell'informativa si registra per chi ha compilato il modulo e, data da lui, per i minorenni di cui
     * risponde ($givenBy = la scheda di chi ha scritto); per un altro adulto no.
     *
     * @param  SiteApplicant  $applicant  per le altre persone il cellulare è quello di chi ha scritto
     * @return string l'id della scheda
     *
     * @throws PeopleError se i dati non sono validi o il codice fiscale è già in anagrafica
     */
    public function create(array $applicant, ?string $givenBy = null): string;
}
