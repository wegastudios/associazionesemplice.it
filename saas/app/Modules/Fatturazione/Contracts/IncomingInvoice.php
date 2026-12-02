<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Contracts;

/** Fattura passiva scaricata dal ponte: identificativo (cresce nel tempo), nome del file, XML così com'è arrivato e istante di arrivo. */
final readonly class IncomingInvoice
{
    public function __construct(
        public string $id,
        public string $fileName,
        public string $xml,
        public ?string $receivedAt = null,
    ) {}
}
