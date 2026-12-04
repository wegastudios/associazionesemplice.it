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

    public function rosters(?string $date = null): array
    {
        $month = substr($date ?? now()->toDateString(), 0, 7);
        $enrolled = [];
        foreach ($this->connection()->table('app.enrollments as e')
            ->join('app.activities as a', 'a.id', '=', 'e.activity_id')
            ->whereNull('a.archived_at')->whereNull('e.cancelled_at')
            ->where('e.start_month', '<=', $month)
            ->where(fn (Builder $q): Builder => $q->whereNull('e.end_month')->orWhere('e.end_month', '>=', $month))
            ->distinct()->orderBy('e.person_id')->get(['e.activity_id', 'e.person_id']) as $row) {
            if (is_string($row->activity_id) && is_string($row->person_id)) {
                $enrolled[$row->activity_id][] = $row->person_id;
            }
        }

        $s = static fn (mixed $v): string => is_string($v) ? $v : (is_int($v) ? (string) $v : '');
        $rosters = [];
        foreach ($this->connection()->table('app.activities')->whereNull('archived_at')
            ->orderByDesc('social_year')->orderBy('name')->get(['id', 'name', 'kind', 'social_year']) as $a) {
            $ids = $enrolled[$s($a->id)] ?? [];
            $rosters[] = [
                'id' => $s($a->id), 'name' => $s($a->name), 'kind' => $s($a->kind),
                'social_year' => $s($a->social_year), 'enrolled' => $ids, 'count' => count($ids),
            ];
        }

        return $rosters;
    }

    public function presentIds(string $from, string $to): array
    {
        return $this->ids($this->connection()->table('app.attendance')->where('present', true)
            ->whereBetween('lesson_date', [$from, $to])->distinct()->orderBy('person_id')->pluck('person_id')->all());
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
