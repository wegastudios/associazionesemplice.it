<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Carbon\CarbonImmutable;

/** Un documento che si può copiare nel cloud dell'associazione ({@see CopyableDocuments}). */
final readonly class CopyableDocument
{
    public function __construct(
        public string $id,
        /** Impronta SHA-256 del contenuto in chiaro: se cambia, il documento si copia di nuovo. */
        public string $sha256,
        /** Data che decide l'anno fiscale e apre il nome del file. */
        public CarbonImmutable $date,
        public string $mime,
        /** Dati sanitari o simili: si copiano solo con la spunta a parte, spenta di partenza. */
        public bool $sensitive = false,
    ) {}
}
