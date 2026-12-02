<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Services;

use RuntimeException;

/** Quota di fatture esaurita (o pacchetto non attivo): il messaggio si mostra così com'è. */
final class QuotaExceeded extends RuntimeException {}
