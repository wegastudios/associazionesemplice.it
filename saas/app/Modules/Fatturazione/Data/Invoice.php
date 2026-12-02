<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Data;

/**
 * Fattura da emettere, tutta in dati semplici: il costruttore XML e i controlli non toccano il database.
 * `type`: TD01 fattura, TD04 nota di credito (con `relatedNumber` e `relatedDate` della fattura che corregge).
 * `date` in formato Y-m-d. `recipientCode`: codice SDI di 7 caratteri, «0000000» (con PEC o senza) o «XXXXXXX» per l'estero.
 */
final readonly class Invoice
{
    /**
     * @param  list<InvoiceLine>  $lines
     * @param  list<string>  $notes  causali
     */
    public function __construct(
        public string $type,
        public string $number,
        public string $date,
        public Party $seller,
        public string $sellerRegime,
        public Party $buyer,
        public string $recipientCode,
        public ?string $recipientPec,
        public array $lines,
        public bool $stampDuty = false,
        public ?Payment $payment = null,
        public array $notes = [],
        public ?string $relatedNumber = null,
        public ?string $relatedDate = null,
    ) {}
}
