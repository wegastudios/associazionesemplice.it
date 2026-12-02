<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Contracts;

use RuntimeException;

/**
 * Il ponte non risponde o rifiuta la richiesta: il messaggio è leggibile da chi usa il gestionale. `code` è il codice
 * stabile del ponte (xml_non_valido, azienda_non_configurata, fornitore_non_disponibile…); `retryable` dice se vale la
 * pena riprovare (5xx e 429) o se l'errore è definitivo (4xx).
 */
final class SdiBridgeError extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = '', public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
