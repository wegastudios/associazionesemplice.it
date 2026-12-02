<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Contracts;

use RuntimeException;

/** Una comunicazione che non si può creare o mandare: il messaggio è per l'operatore. */
final class BroadcastError extends RuntimeException {}
