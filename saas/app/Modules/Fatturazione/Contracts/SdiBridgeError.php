<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Contracts;

use RuntimeException;

/** Il ponte non risponde o rifiuta la richiesta: il messaggio è leggibile da chi usa il gestionale. */
final class SdiBridgeError extends RuntimeException {}
