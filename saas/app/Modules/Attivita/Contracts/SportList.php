<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/** L'elenco degli sport tra cui scegliere in un'attività: lo fornisce l'add-on Sport, se è attivo. */
interface SportList
{
    /** @return list<string> */
    public function sports(): array;
}
