<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Contracts;

use RuntimeException;

/** Operazione sulla moneta interna rifiutata: il messaggio si mostra così com'è. */
final class CreditError extends RuntimeException {}
