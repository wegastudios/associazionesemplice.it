<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Destinations;

use RuntimeException;
use Throwable;

/** Errore di una destinazione. Il messaggio non contiene mai token, nomi di file o risposte del servizio. */
final class CloudException extends RuntimeException
{
    public function __construct(public readonly CloudFailure $failure, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message === '' ? $failure->value : $message, 0, $previous);
    }
}
