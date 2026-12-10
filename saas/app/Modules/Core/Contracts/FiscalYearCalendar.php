<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Carbon\CarbonImmutable;

/** Gli anni fiscali dell'associazione corrente, con inizio, fine e chiusura nel gestionale (null se aperto). */
interface FiscalYearCalendar
{
    /** @return list<array{starts: CarbonImmutable, ends: CarbonImmutable, closed: ?CarbonImmutable}> */
    public function years(): array;
}
