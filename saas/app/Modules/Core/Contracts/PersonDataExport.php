<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Una parte del fascicolo dei dati di UNA persona, per la richiesta di accesso (art. 15 GDPR; dal Privacy::export del
 * plugin). Ogni modulo registra la sua con il tag PersonDataExport::TAG e restituisce solo i dati di quella persona: dei
 * terzi (ospiti, persone prenotate da lei) al massimo nome e contatto che ha inserito lei. Mai segreti, codici o file.
 */
interface PersonDataExport
{
    public const TAG = 'saas.person-data-export';

    /** @return array<string, mixed> chiave del fascicolo => dati (solo valori scalari, liste e mappe) */
    public function sections(string $personId): array;
}
