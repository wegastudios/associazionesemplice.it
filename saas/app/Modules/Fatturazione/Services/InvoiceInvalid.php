<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use RuntimeException;

/** La fattura non si può emettere o inviare: `errors` elenca i problemi, uno per riga, in italiano. */
final class InvoiceInvalid extends RuntimeException
{
    /** @param  list<string>  $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
