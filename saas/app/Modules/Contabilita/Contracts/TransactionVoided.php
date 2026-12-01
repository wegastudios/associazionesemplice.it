<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * Evento: un movimento (con il suo gruppo) è stato stornato in prima nota. Arriva dentro la stessa transazione dello
 * storno, nell'associazione corrente: chi ascolta può riallineare i propri dati (per esempio un rimborso pagato torna da pagare).
 */
final readonly class TransactionVoided
{
    public function __construct(public string $transactionId) {}
}
