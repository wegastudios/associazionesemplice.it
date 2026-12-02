<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Data;

/** Cedente o cessionario di una fattura: persona giuridica (`name`) o fisica (`firstName` e `lastName`). */
final readonly class Party
{
    public function __construct(
        public ?string $name,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $vatId,
        public ?string $fiscalCode,
        public string $street,
        public ?string $streetNumber,
        public string $zip,
        public string $city,
        public ?string $province,
        public string $country = 'IT',
    ) {}
}
