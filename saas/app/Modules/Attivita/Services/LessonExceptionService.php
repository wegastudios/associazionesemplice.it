<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Attivita\Rules\CourseCalendar;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgTexts;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Annullare o spostare una lezione di un corso (dal plugin, LessonExceptions, passo C2): il calendario, le presenze, la prova
 * e il blocco delle risorse seguono. Non si tocca una lezione in un anno fiscale chiuso. A scelta parte un avviso agli iscritti.
 */
final readonly class LessonExceptionService
{
    /** «Annulla questa lezione e le successive»: al massimo 400 giorni avanti (come il plugin). */
    private const MAX_DAYS = 400;

    /** La scheda mostra le lezioni dei prossimi 60 giorni. */
    public const DAYS_SHOWN = 60;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ActivityService $activities,
        private SessionService $sessions,
        private AuditLog $audit,
        private LessonCreditService $credits,
    ) {}

    /**
     * Le lezioni dei prossimi 60 giorni e le lezioni cambiate (da oggi in poi), per la scheda del corso.
     *
     * @return array{lessons: list<string>, red: list<array{date: string, reason: string}>, changed: list<array{id: string, date: string, action: string, new_date: string|null, note: string|null}>}
     */
    public function card(Activity $a): array
    {
        if ($a->kind !== ActivityKind::Course) {
            return ['lessons' => [], 'red' => [], 'changed' => []];
        }
        $today = now('Europe/Rome')->toDateString();
        $year = $this->activities->year($a);
        $to = date('Y-m-d', (int) strtotime($today.' +'.self::DAYS_SHOWN.' days'));
        $courseFrom = $a->starts_on?->format('Y-m-d') ?? $year['start'];
        $courseTo = $a->ends_on?->format('Y-m-d') ?? $year['end'];
        $lessons = LessonCalendar::dates($a, $courseFrom, $courseTo, $today, $to);
        $red = LessonCalendar::skipped($a, $courseFrom, $courseTo, $today, $to);
        $changed = array_values(LessonException::query()->where('activity_id', $a->id)
            ->where(static fn ($w) => $w->where('lesson_date', '>=', $today)->orWhere('new_date', '>=', $today))->orderBy('lesson_date')->get()
            ->map(static fn (LessonException $e): array => ['id' => $e->id, 'date' => $e->lesson_date->format('Y-m-d'), 'action' => $e->action,
                'new_date' => $e->new_date?->format('Y-m-d'), 'note' => $e->note])->all());

        return ['lessons' => $lessons, 'red' => $red, 'changed' => $changed];
    }

    /**
     * Annulla la lezione del $date (con $fromHere: anche le successive dello stesso giorno della settimana, fino alla fine del
     * corso o dell'anno, al massimo 400 giorni; le passate non si toccano). Restituisce le lezioni annullate e gli avvisati.
     *
     * @return array{cancelled: int, notified: int|null}
     */
    public function cancel(string $activityId, string $date, bool $fromHere, ?string $note, bool $notify, ?string $userId): array
    {
        $a = $this->course($activityId);
        $this->assertLesson($a, $date);
        $dates = [$date];
        if ($fromHere) {
            $year = $this->activities->year($a);
            $end = min($a->ends_on?->format('Y-m-d') ?? $year['end'], date('Y-m-d', (int) strtotime($date.' +'.self::MAX_DAYS.' days')));
            $dates = array_values(array_filter(CourseCalendar::dates([(int) date('N', (int) strtotime($date))], $a->starts_on?->format('Y-m-d'), $end, $date, $end,
                LessonException::forActivity($a->id)), static fn (string $d): bool => $d >= $date));
        }
        $note = self::clean($note);
        $n = 0;
        $this->connection()->transaction(function () use ($a, $dates, $note, $userId, &$n): void {
            foreach ($dates as $d) {
                $this->assertYearOpen($d);
                if (LessonException::query()->where('activity_id', $a->id)->where('lesson_date', $d)->exists()) {
                    continue; // già cambiata: resta com'è
                }
                LessonException::query()->create(['activity_id' => $a->id, 'lesson_date' => $d, 'action' => 'cancel', 'note' => $note, 'created_by' => $userId]);
                $n++;
            }
        });
        $this->audit->record('lesson.cancelled', 'app.activities', $a->id, ['from' => $date, 'count' => $n, 'following' => $fromHere]);
        foreach ($dates as $d) {
            $this->credits->sync($a, $d);
        }
        $text = $fromHere
            ? 'Le lezioni di '.$a->name.' dal '.self::day($date).' in poi sono annullate'.($note !== null ? ' ('.$note.')' : '').'.'
            : 'La lezione di '.$a->name.' del '.self::day($date).' è annullata'.($note !== null ? ' ('.$note.')' : '').'.';

        return ['cancelled' => $n, 'notified' => $notify ? $this->notify($a, $text) : null];
    }

    /**
     * Sposta la lezione del $date al $newDate (orari facoltativi).
     *
     * @return array{notified: int|null}
     */
    public function move(string $activityId, string $date, string $newDate, ?string $start, ?string $end, ?string $note, bool $notify, ?string $userId): array
    {
        $a = $this->course($activityId);
        $this->assertLesson($a, $date);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate) !== 1 || strtotime($newDate) === false) {
            throw new ActivityError('Scegli la nuova data della lezione.');
        }
        if ($newDate === $date) {
            throw new ActivityError('La nuova data è uguale a quella di prima.');
        }
        foreach ([$start, $end] as $t) {
            if ($t !== null && $t !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) !== 1) {
                throw new ActivityError('Orario non valido (scrivi ore e minuti, ad esempio 18:30).');
            }
        }
        $this->assertYearOpen($date);
        $this->assertYearOpen($newDate);
        $this->credits->assertChangeable($a, $date);
        $note = self::clean($note);
        LessonException::query()->updateOrCreate(['activity_id' => $a->id, 'lesson_date' => $date], [
            'action' => 'move', 'new_date' => $newDate, 'new_start' => $start !== '' ? $start : null, 'new_end' => $end !== '' ? $end : null, 'note' => $note, 'created_by' => $userId,
        ]);
        $this->audit->record('lesson.moved', 'app.activities', $a->id, ['date' => $date, 'new_date' => $newDate]);
        $this->credits->sync($a, $date);
        $text = 'La lezione di '.$a->name.' del '.self::day($date).' è spostata al '.self::day($newDate).($start !== null && $start !== '' ? ' alle '.$start : '').($note !== null ? ' ('.$note.')' : '').'.';

        return ['notified' => $notify ? $this->notify($a, $text) : null];
    }

    /** «Tieni la lezione»: in un giorno festivo o di chiusura la lezione si tiene lo stesso. */
    public function keep(string $activityId, string $date, ?string $userId): void
    {
        $a = $this->course($activityId);
        $year = $this->activities->year($a);
        $skipped = array_column(LessonCalendar::skipped($a, $a->starts_on?->format('Y-m-d') ?? $year['start'], $a->ends_on?->format('Y-m-d') ?? $year['end'], $date, $date), 'date');
        if (! in_array($date, $skipped, true)) {
            throw new ActivityError('In quel giorno non c\'è una lezione saltata per festività o chiusura.');
        }
        $this->assertYearOpen($date);
        LessonException::query()->create(['activity_id' => $a->id, 'lesson_date' => $date, 'action' => 'keep', 'created_by' => $userId]);
        $this->audit->record('lesson.kept', 'app.activities', $a->id, ['date' => $date]);
        $this->credits->sync($a, $date);
    }

    /** «Ripristina»: toglie l'eccezione, la lezione torna come da calendario. */
    public function restore(string $activityId, string $exceptionId): void
    {
        $a = $this->course($activityId);
        $e = LessonException::query()->where('activity_id', $a->id)->whereKey($exceptionId)->first() ?? throw new ActivityError('Data della lezione non valida.');
        $this->assertYearOpen($e->lesson_date->format('Y-m-d'));
        $this->credits->assertChangeable($a, $e->lesson_date->format('Y-m-d'));
        if ($e->new_date !== null) {
            $this->assertYearOpen($e->new_date->format('Y-m-d'));
        }
        $e->delete();
        $this->audit->record('lesson.restored', 'app.activities', $a->id, ['date' => $e->lesson_date->format('Y-m-d')]);
        $this->credits->sync($a, $e->lesson_date->format('Y-m-d'));
    }

    private function course(string $activityId): Activity
    {
        $a = $this->activities->find($activityId);
        if ($a->kind !== ActivityKind::Course) {
            throw new ActivityError('Solo le lezioni di un corso si possono annullare o spostare.');
        }

        return $a;
    }

    /** La data è una lezione del corso (dal calendario, senza le eccezioni già fatte). */
    private function assertLesson(Activity $a, string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || strtotime($date) === false) {
            throw new ActivityError('Data della lezione non valida.');
        }
        $year = $this->activities->year($a);
        if (CourseCalendar::dates($a->weekdays, $a->starts_on?->format('Y-m-d') ?? $year['start'], $a->ends_on?->format('Y-m-d') ?? $year['end'], $date, $date) === []) {
            throw new ActivityError('Data della lezione non valida.');
        }
    }

    /** Una lezione in un anno fiscale chiuso non si cambia: contributi e restituzioni di quei mesi dipendono dal calendario. */
    private function assertYearOpen(string $date): void
    {
        $year = $this->connection()->table('app.fiscal_years')->where('status', 'closed')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->value('year');
        if (is_numeric($year)) {
            throw new ActivityError('L\'anno fiscale '.$year.' è chiuso: le lezioni di quel periodo non si cambiano più. Per correggerle riapri l\'anno dal Rendiconto.');
        }
    }

    /** «Cambio lezione: <corso>» a tutti gli iscritti attivi con l'email. Restituisce quanti sono stati avvisati. */
    private function notify(Activity $a, string $text): int
    {
        $ids = Enrollment::query()->where('activity_id', $a->id)->whereNull('end_month')->pluck('person_id')->all();
        $n = 0;
        ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
        foreach ($this->connection()->table('app.people')->whereIn('id', $ids)->get(['first_name', 'email']) as $p) {
            $v = get_object_vars($p);
            $email = is_string($v['email'] ?? null) ? $v['email'] : '';
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            try {
                Notification::route('mail', $email)->notify(new GroupBookingNotification(OrgTexts::say('Cambio lezione: {attivita}', ['attivita' => $a->name]), 'Ciao '.(is_string($v['first_name'] ?? null) ? $v['first_name'] : '').',', [$text], $area, $org));
                $n++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    private static function clean(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 190);
    }

    private static function day(string $date): string
    {
        return date('d/m/Y', (int) strtotime($date));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
