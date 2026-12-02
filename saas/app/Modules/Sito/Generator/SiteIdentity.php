<?php

declare(strict_types=1);

namespace App\Modules\Sito\Generator;

/**
 * Dati dell'ente che il sito mostra sempre (piè di pagina, contatti): arrivano dal gestionale, non dall'AI né dal
 * cliente, e sono solo dati pubblici dell'associazione (mai dati dei soci).
 */
final readonly class SiteIdentity
{
    public function __construct(
        public string $name,
        public ?string $taxCode = null,
        public ?string $vatNumber = null,
        public ?string $address = null,
        public ?string $email = null,
        public ?string $phone = null,
    ) {}
}
