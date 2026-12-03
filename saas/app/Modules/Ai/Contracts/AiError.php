<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

use RuntimeException;

/** Errore dell'AI con un messaggio leggibile per l'operatore: mai la chiave, mai il corpo della risposta del fornitore. */
final class AiError extends RuntimeException {}
