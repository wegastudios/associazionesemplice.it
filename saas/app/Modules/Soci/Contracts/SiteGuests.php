<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Chi chiede un posto dal sito senza essere socio (dal plugin, EventRequests::new_guest): i controlli dei dati del modulo,
 * la scheda già in anagrafica con lo stesso codice fiscale e la registrazione di un ospite senza socio ospitante (via_site).
 *
 * @phpstan-type SiteApplicant array{first_name: string, last_name: string, email: string, phone: string, tax_code: string, birth_date: string}
 * @phpstan-type KnownPerson array{id: string, type: string, first_name: string, last_name: string, birth_date: string|null}
 */
interface SiteGuests
{
    /**
     * Controlla i dati del modulo: nome, cognome, email, cellulare, codice fiscale e data di nascita validi, persona maggiorenne
     * (i minorenni li prenota la segreteria). Restituisce i messaggi da mostrare (vuoto = validi) e i dati ripuliti.
     *
     * @param  array<string, mixed>  $applicant
     * @return array{errors: list<string>, applicant: SiteApplicant}
     */
    public function check(array $applicant): array;

    /**
     * La scheda attiva (non eliminata né anonimizzata) con questo codice fiscale, o null.
     *
     * @return KnownPerson|null
     */
    public function byTaxCode(string $taxCode): ?array;

    /**
     * Registra un ospite senza socio ospitante (via_site). L'email si mette solo se nessun'altra persona la usa.
     *
     * @param  SiteApplicant  $applicant
     * @return string l'id della scheda
     *
     * @throws PeopleError se i dati non sono validi o il codice fiscale è già in anagrafica
     */
    public function create(array $applicant): string;
}
