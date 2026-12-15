<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\PersonActivities;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Rules\PaymentCalc;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;

/** Lo storico di una persona nelle attività, per la sua scheda (vedi il contratto). Le ultime 100 date prenotate. */
final readonly class PersonActivityHistory implements PersonActivities
{
    private const BOOKINGS = 100;

    private const STATES = [PaymentCalc::PAID => 'pagato', PaymentCalc::PARTIAL => 'in parte', PaymentCalc::UNPAID => 'da pagare', PaymentCalc::ADVANCE => 'anticipo'];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ActivityService $activities,
    ) {}

    public function history(string $personId): array
    {
        return ['courses' => $this->courses($personId), 'bookings' => $this->bookings($personId)];
    }

    /** @return list<array{activity_id: string, name: string, kind: string, year: string, from: string, to: string|null, archived: bool, due: int, paid: int, regular: bool, months: list<array{month: string, due: int, paid: int, state: string}>}> */
    private function courses(string $personId): array
    {
        $ids = array_values(array_filter(Enrollment::query()->where('person_id', $personId)->pluck('activity_id')->all(), 'is_string'));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Activity::query()->whereIn('id', $ids)->orderByDesc('social_year')->orderBy('name')->get() as $a) {
            foreach ($this->activities->status($a) as $s) {
                if ($s['person_id'] !== $personId) {
                    continue;
                }
                $out[] = [
                    'activity_id' => $a->id,
                    'name' => $a->name,
                    'kind' => $a->kind->label(),
                    'year' => $a->social_year,
                    'from' => ActivityService::monthLabel($s['start_month']),
                    'to' => $s['end_month'] === null ? null : ActivityService::monthLabel($s['end_month']),
                    'archived' => $a->archived_at !== null,
                    'due' => $s['summary']['total_due'],
                    'paid' => $s['summary']['total_paid'],
                    'regular' => $s['summary']['regular'],
                    'months' => array_map(static fn (array $m): array => [
                        'month' => ActivityService::monthLabel($m['month']), 'due' => $m['due'], 'paid' => $m['paid'], 'state' => self::STATES[$m['state']] ?? $m['state'],
                    ], $s['summary']['months']),
                ];
            }
        }

        return $out;
    }

    /** @return list<array{activity_id: string, name: string, date: string, start: string|null, fee: int, state: string}> */
    private function bookings(string $personId): array
    {
        $c = $this->db->connection($this->context->require()->connection);
        $rows = $c->table('app.session_bookings as b')
            ->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->leftJoin('app.attendance as t', static function (JoinClause $j): void {
                $j->on('t.activity_id', '=', 's.activity_id')->on('t.lesson_date', '=', 's.session_date')->on('t.person_id', '=', 'b.person_id');
            })
            ->where('b.person_id', $personId)
            ->orderByDesc('s.session_date')->orderByDesc('s.start_time')->limit(self::BOOKINGS)
            ->get(['a.id as activity_id', 'a.name', 's.session_date', 's.start_time', 's.cancelled_at as session_cancelled', 'b.status', 'b.declined_at', 'b.transferred_to', 'b.fee_due_cents', 't.present']);
        $today = now('Europe/Rome')->toDateString();
        $out = [];
        foreach ($rows as $row) {
            $r = is_object($row) ? get_object_vars($row) : [];
            $date = is_string($r['session_date'] ?? null) ? $r['session_date'] : '';
            $state = match (true) {
                ($r['session_cancelled'] ?? null) !== null => 'data annullata',
                ($r['transferred_to'] ?? null) !== null => 'posto ceduto a un\'altra persona',
                ($r['status'] ?? null) === 'cancelled' => 'prenotazione annullata',
                ($r['declined_at'] ?? null) !== null => 'non partecipa',
                ($r['present'] ?? null) === true => 'è venuto',
                $date < $today => 'prenotato, ingresso non registrato',
                default => 'prenotato',
            };
            $out[] = [
                'activity_id' => is_string($r['activity_id'] ?? null) ? $r['activity_id'] : '',
                'name' => is_string($r['name'] ?? null) ? $r['name'] : '',
                'date' => substr($date, 8, 2).'/'.substr($date, 5, 2).'/'.substr($date, 0, 4),
                'start' => is_string($r['start_time'] ?? null) ? substr($r['start_time'], 0, 5) : null,
                'fee' => is_numeric($r['fee_due_cents'] ?? null) ? (int) $r['fee_due_cents'] : 0,
                'state' => $state,
            ];
        }

        return $out;
    }
}
