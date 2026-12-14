<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * Voce di un incasso: una categoria, un importo lordo in centesimi. Lo sconto (come il plugin) è quanto si è tolto dal
 * prezzo: la voce conta come pagata per importo + sconto; il motivo finisce nella descrizione del movimento.
 */
final readonly class IncomeLine
{
    public function __construct(
        public string $categoryId,
        public int $amountCents,
        public string $description = '',
        public ?string $competenceMonth = null,
        public ?int $vatRate = null,
        public int $discountCents = 0,
        public string $discountNote = '',
        // Persona e attività della riga, se diverse da quelle dell'incasso (cassa per più persone, come il plugin).
        public ?string $personId = null,
        public ?string $activityId = null,
    ) {}
}
