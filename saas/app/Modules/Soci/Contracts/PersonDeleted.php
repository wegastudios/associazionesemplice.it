<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Evento: una persona è stata eliminata, cioè resa anonima (dal plugin, `asem_person_deleted`). Si emette dentro la
 * transazione dell'eliminazione, subito prima di rendere anonima la scheda (che quindi è ancora leggibile, salvo per chi
 * era già eliminato senza essere anonimo e passa dalla rete notturna): chi lo ascolta cancella o rende anonimi i suoi dati
 * della persona (accessi all'area soci, nomi copiati nelle voci, importi a favore aperti). Se solleva un'eccezione
 * l'eliminazione non avviene. $fullName è il nome com'era prima («Nome Cognome»): serve solo a toglierlo dai testi
 * dove è stato copiato e non si salva mai.
 */
final readonly class PersonDeleted
{
    public function __construct(public string $personId, public string $fullName) {}
}
