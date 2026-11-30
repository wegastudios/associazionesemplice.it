<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Eccezione a una lezione di un corso: annullata, spostata o tenuta in un giorno festivo (vedi la migrazione).
 *
 * @property string $id
 * @property string $activity_id
 * @property CarbonImmutable $lesson_date
 * @property string $action cancel|move|keep
 * @property CarbonImmutable|null $new_date
 * @property string|null $new_start
 * @property string|null $new_end
 * @property string|null $note
 * @property string|null $created_by
 */
final class LessonException extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.lesson_exceptions';

    /** @var list<string> */
    protected $fillable = ['activity_id', 'lesson_date', 'action', 'new_date', 'new_start', 'new_end', 'note', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['lesson_date' => 'immutable_date', 'new_date' => 'immutable_date'];
    }

    /**
     * Le eccezioni di un corso, nella forma che legge il calendario.
     *
     * @return list<array{date: string, action: string, new_date: string|null}>
     */
    public static function forActivity(string $activityId): array
    {
        return array_values(self::query()->where('activity_id', $activityId)->orderBy('lesson_date')->get()
            ->map(static fn (self $e): array => ['date' => $e->lesson_date->format('Y-m-d'), 'action' => $e->action, 'new_date' => $e->new_date?->format('Y-m-d')])->all());
    }
}
