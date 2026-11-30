<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Attivita\Rules\CourseCalendar;
use App\Modules\Attivita\Rules\RedDays;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Support\Facades\DB;

/**
 * Le lezioni di un corso con tutto ciò che le cambia: eccezioni (C2), giorni rossi scelti dal corso (C3) e presenze già
 * segnate (una lezione con le presenze non sparisce). Un punto solo per presenze, prova, risorse e scheda del corso.
 */
final class LessonCalendar
{
    /** Patrono e chiusure con la loro storia (attivita.red_history, JSON). */
    public const RED_HISTORY = 'attivita.red_history';

    /** @return list<string> le lezioni tra $from e $to, in ordine */
    public static function dates(Activity $a, ?string $courseFrom, ?string $courseTo, string $from, string $to): array
    {
        if (! is_string($a->getKey())) {
            return CourseCalendar::dates($a->weekdays, $courseFrom, $courseTo, $from, $to, [], self::red($a, $from, $to));
        }

        if (! $a->exists) {
            return CourseCalendar::dates($a->weekdays, $courseFrom, $courseTo, $from, $to, [], self::red($a, $from, $to));
        }

        return CourseCalendar::dates($a->weekdays, $courseFrom, $courseTo, $from, $to, LessonException::forActivity($a->id), self::red($a, $from, $to), self::attended($a, $from, $to));
    }

    /** @return list<array{date: string, reason: string}> le lezioni saltate per un giorno rosso */
    public static function skipped(Activity $a, ?string $courseFrom, ?string $courseTo, string $from, string $to): array
    {
        return CourseCalendar::skipped($a->weekdays, $courseFrom, $courseTo, $from, $to, LessonException::forActivity($a->id), self::red($a, $from, $to), self::attended($a, $from, $to));
    }

    /**
     * I giorni rossi che valgono per il corso: solo dove il corso ha scelto di saltarli, dal giorno in cui l'ha scelto.
     *
     * @return array<string, string> data => motivo
     */
    public static function red(Activity $a, string $from, string $to): array
    {
        $periods = (string) $a->red_periods;
        if ($periods === '') {
            return [];
        }
        $all = RedDays::betweenHistory($from, $to, RedDays::decodeHistory(app(OrgSettings::class)->get(self::RED_HISTORY)));

        return array_filter($all, static fn (string $d): bool => RedDays::inPeriods($periods, $d), ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> le date con le presenze segnate */
    private static function attended(Activity $a, string $from, string $to): array
    {
        return array_values(array_unique(array_map(static fn (mixed $d): string => substr(is_string($d) ? $d : '', 0, 10),
            DB::connection($a->getConnectionName())->table('app.attendance')->where('activity_id', $a->id)->whereBetween('lesson_date', [$from, $to])->pluck('lesson_date')->all())));
    }
}
