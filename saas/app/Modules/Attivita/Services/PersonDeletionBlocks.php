<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\PersonDeletionCheck;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * Prima di eliminare una persona (dal plugin, Privacy::blocker e ActivityService::has_future_for_others): niente corsi
 * con l'iscrizione ancora aperta, niente prenotazioni a date da oggi in poi, né sue né fatte da lei per altri.
 */
final readonly class PersonDeletionBlocks implements PersonDeletionCheck
{
    public const ENROLLED = 'È iscritta a un corso: termina prima l\'iscrizione.';

    public const FUTURE = 'Ha prenotazioni future: annullale prima.';

    public const FOR_OTHERS = 'Ha prenotato per altre persone a date future: annulla prima quelle prenotazioni.';

    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function blockers(string $personId): array
    {
        $out = [];
        if ($this->connection()->table('app.enrollments')->where('person_id', $personId)->whereNull('end_month')->whereNull('cancelled_at')->exists()) {
            $out[] = self::ENROLLED;
        }
        if ($this->future()->where('b.person_id', $personId)->exists()) {
            $out[] = self::FUTURE;
        }
        if ($this->future()->where('b.booked_by', $personId)->where('b.person_id', '<>', $personId)->exists()) {
            $out[] = self::FOR_OTHERS;
        }

        return $out;
    }

    /** Prenotazioni attive a date da oggi in poi (anche quelle di più giorni ancora in corso). */
    private function future(): Builder
    {
        return $this->connection()->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->where('b.status', 'booked')->whereNull('s.cancelled_at')
            ->whereRaw('coalesce(s.end_date, s.session_date) >= ?', [now('Europe/Rome')->toDateString()]);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
