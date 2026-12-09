<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Carbon\CarbonImmutable;

/**
 * Un documento con il suo file ({@see DocumentRetention}): $date è la data che lo mette in un anno fiscale (il movimento,
 * la spesa, l'emissione), $storedAt quando è stato caricato o emesso.
 */
final readonly class RetainedDocument
{
    public function __construct(
        public string $id,
        public CarbonImmutable $date,
        public CarbonImmutable $storedAt,
        public int $bytes,
    ) {}
}
