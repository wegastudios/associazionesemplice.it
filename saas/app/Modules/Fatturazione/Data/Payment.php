<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Data;

/** Pagamento in un'unica soluzione. `mode` è il codice MPxx dello schema (MP05 bonifico, MP08 carta, MP01 contanti…). */
final readonly class Payment
{
    public function __construct(
        public string $mode,
        public ?string $iban = null,
        public ?string $dueDate = null,
    ) {}
}
