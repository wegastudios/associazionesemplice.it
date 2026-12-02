<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use RuntimeException;

/** Un'operazione sui siti non permessa: il messaggio è per l'operatore. */
final class SiteError extends RuntimeException {}
