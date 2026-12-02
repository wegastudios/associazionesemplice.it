<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Altri nomi di terzo livello già presi (nome.associazionesemplice.it), oltre agli slug delle associazioni e ai nomi
 * riservati: per esempio gli indirizzi dei siti (add-on Sito). Il controllo unico è {@see OrgDirectory::slugTaken()},
 * che chiede a tutte le fonti registrate con il tag SubdomainNameSource::TAG: così un'associazione nuova non prende il
 * nome di un sito e un sito non prende il nome di un'associazione.
 */
interface SubdomainNameSource
{
    public const TAG = 'saas.subdomain-names';

    /** Il nome (già in minuscolo) è usato da questa fonte. */
    public function taken(string $name): bool;
}
