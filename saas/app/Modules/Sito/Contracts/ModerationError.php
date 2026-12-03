<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

use RuntimeException;

/** Un'azione di moderazione non valida (motivo mancante, sito inesistente, già sospeso…): il messaggio è per lo staff. */
final class ModerationError extends RuntimeException {}
