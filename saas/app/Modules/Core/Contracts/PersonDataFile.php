<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/** Il fascicolo dei dati di una persona, con le parti di tutti i moduli (PersonDataExport). */
interface PersonDataFile
{
    /** @return array<string, mixed> */
    public function export(string $personId): array;
}
