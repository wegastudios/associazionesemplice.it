<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

final readonly class Expense
{
    public function __construct(
        public string $date,
        public string $accountId,
        public string $categoryId,
        public int $amountCents,
        public ?PaymentMethod $method = null,
        public string $description = '',
        public ?string $personId = null,
        public ?string $documentRef = null,
        public ?int $vatRate = null,
        public ?string $activityId = null,
        public bool $reverseCharge = false,
        public ?string $refundOf = null, // l'incasso che questa uscita restituisce (cancellazioni e rimborsi)
        // Storno dell'entrata: la restituzione di un incasso, sulla voce d'entrata dell'incasso (nel rendiconto si sottrae dall'entrata).
        public bool $reversal = false,
        // Spesa in uso promiscuo: la percentuale dell'IVA detraibile, in centesimi di punto (null = tutta detraibile).
        public ?int $vatDeductibleBp = null,
    ) {}
}
