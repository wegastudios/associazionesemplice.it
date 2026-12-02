<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Contracts;

/** Fattura passiva scaricata dal ponte: identificativo (cresce nel tempo), nome del file e XML così com'è arrivato. */
final readonly class IncomingInvoice
{
    public function __construct(
        public string $id,
        public string $fileName,
        public string $xml,
    ) {}
}
