<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/** Incasso: una o più voci, un solo conto e una sola modalità; con $receipt riceve il numero di ricevuta. $activityId è il centro di costo. Con $accountFee (di norma) si registra anche la commissione di incasso del conto, se ne ha una; l'import dello storico non la aggiunge. $payerId: chi paga, se non è la persona (la ricevuta è sua, l'incasso resta della persona). */
final readonly class Income
{
    /** @param  list<IncomeLine>  $lines */
    public function __construct(
        public string $date,
        public string $accountId,
        public array $lines,
        public ?PaymentMethod $method = null,
        public ?string $personId = null,
        public bool $receipt = true,
        public ?string $documentRef = null,
        public ?string $activityId = null,
        public bool $accountFee = true,
        public ?string $payerId = null,
    ) {}
}
