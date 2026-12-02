<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/** Vedi ActivityParticipants. */
final readonly class ActivityParticipantsService implements ActivityParticipants
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function enrolled(string $activityId, ?string $date = null): array
    {
        $month = substr($date ?? now()->toDateString(), 0, 7);

        return $this->ids($this->connection()->table('app.enrollments')
            ->where('activity_id', $activityId)->whereNull('cancelled_at')
            ->where('start_month', '<=', $month)
            ->where(fn (Builder $q): Builder => $q->whereNull('end_month')->orWhere('end_month', '>=', $month))
            ->distinct()->pluck('person_id')->all());
    }

    public function booked(string $activityId, ?string $date = null): array
    {
        $query = $this->connection()->table('app.session_bookings as b')
            ->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->where('s.activity_id', $activityId)->whereNull('s.cancelled_at')->where('b.status', 'booked');
        $date === null ? $query->where('s.session_date', '>=', now()->toDateString()) : $query->where('s.session_date', $date);

        return $this->ids($query->distinct()->pluck('b.person_id')->all());
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return list<string>
     */
    private function ids(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
