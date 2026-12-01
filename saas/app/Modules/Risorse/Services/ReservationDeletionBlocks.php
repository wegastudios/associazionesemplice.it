<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\PersonDeletionCheck;
use Illuminate\Database\DatabaseManager;

/** Prima di eliminare una persona: niente prenotazioni di risorse attive da oggi in poi (anche quelle ancora in corso). */
final readonly class ReservationDeletionBlocks implements PersonDeletionCheck
{
    public const FUTURE = 'Ha prenotazioni future: annullale prima.';

    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function blockers(string $personId): array
    {
        $future = $this->db->connection($this->context->require()->connection)->table('app.reservations')
            ->where('person_id', $personId)->where('kind', 'booking')->where('status', 'booked')
            ->whereRaw('coalesce(ends_at, starts_at) >= ?', [now('Europe/Rome')->startOfDay()->format('Y-m-d H:i:s')])
            ->exists();

        return $future ? [self::FUTURE] : [];
    }
}
