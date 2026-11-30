<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/** Un'iscrizione a un corso è stata chiusa: per i mesi dopo $lastMonth non si deve più nulla (chi ha pagato in anticipo va rimborsato). */
final readonly class EnrollmentClosed
{
    public function __construct(
        public string $activityId,
        public string $personId,
        public string $lastMonth,
    ) {}
}
