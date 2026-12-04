<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Turno di un iscritto a un corso a turni (vedi la migrazione course_slots): fisso (weekday, da from_date fino a until_date)
 * oppure prenotato per una lezione (lesson_date, PR 6). Le righe tolte hanno voided_at.
 *
 * @property string $id
 * @property string $activity_id
 * @property string $person_id
 * @property int $weekday
 * @property CarbonImmutable|null $lesson_date
 * @property string $slot_start
 * @property CarbonImmutable|null $from_date
 * @property CarbonImmutable|null $until_date
 * @property string|null $group_key
 * @property string|null $booked_by
 * @property CarbonImmutable|null $voided_at
 * @property string|null $created_by
 */
final class CourseSlot extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.course_slots';

    /** @var list<string> */
    protected $fillable = ['activity_id', 'person_id', 'weekday', 'lesson_date', 'slot_start', 'from_date', 'until_date', 'group_key', 'booked_by', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['weekday' => 'integer', 'lesson_date' => 'immutable_date', 'from_date' => 'immutable_date', 'until_date' => 'immutable_date', 'voided_at' => 'immutable_datetime'];
    }
}
