<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

use RuntimeException;

/** Chi agisce dall'area soci non gestisce quell'evento (o la funzione è spenta): la pagina risponde 404. */
final class EventStaffDenied extends RuntimeException {}
