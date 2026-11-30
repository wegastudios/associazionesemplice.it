<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Attivita\Rules\Fruition;

/**
 * I dati per la regola del già fruito (passo R1): le date non annullate con orario (eventi) e le lezioni del corso fino a
 * oggi dal calendario (eccezioni, giorni rossi, presenze). Il giorno è quello di Roma.
 *
 * @phpstan-import-type Context from Fruition
 */
final readonly class FruitionContext
{
    public function __construct(
        private ActivityService $activities,
        private CourseMonths $months,
    ) {}

    /** @return Context */
    public function for(Activity $a): array
    {
        $now = now('Europe/Rome');
        $ctx = ['today' => $now->toDateString(), 'now' => $now->format('H:i'), 'sessions' => [], 'held' => []];
        foreach (ActivitySession::query()->where('activity_id', $a->id)->whereNull('cancelled_at')->get(['id', 'session_date', 'start_time']) as $s) {
            $ctx['sessions'][$s->id] = ['date' => $s->session_date->format('Y-m-d'), 'start' => is_string($s->start_time) ? substr($s->start_time, 0, 5) : ''];
            $ctx['held'][] = $s->session_date->format('Y-m-d');
        }
        if ($a->kind === ActivityKind::Course) {
            $year = $this->activities->year($a);
            $from = $a->starts_on?->format('Y-m-d') ?? $year['start'];
            $ctx['held'] = $from > $ctx['today'] ? [] : LessonCalendar::dates($a, $from, $a->ends_on?->format('Y-m-d') ?? $year['end'], $from, $ctx['today']);
        }
        sort($ctx['held']);

        return $ctx;
    }

    /**
     * Le lezioni di un mese del corso: fissate per i corsi a lezioni, altrimenti dal calendario. Vuoto per gli eventi.
     *
     * @return list<string>
     */
    public function monthDates(Activity $a, string $month): array
    {
        if ($a->kind !== ActivityKind::Course) {
            return [];
        }
        if (CourseMonths::applies($a)) {
            return $this->months->fixed($a, $month) ?? $this->months->live($a, $month);
        }
        $year = $this->activities->year($a);

        return LessonCalendar::dates($a, $a->starts_on?->format('Y-m-d') ?? $year['start'], $a->ends_on?->format('Y-m-d') ?? $year['end'], $month.'-01', date('Y-m-t', (int) strtotime($month.'-01')));
    }

    /**
     * Corsi a lezioni: le lezioni del mese che contano per la restituzione e l'importo che le copre. Una lezione annullata in
     * un mese fissato ha già il suo importo a favore (che si restituisce a parte): esce dalle lezioni e il suo prezzo esce
     * dall'importo, altrimenti si restituirebbe due volte (giro sulla demo, 30/11/2026).
     *
     * @param  list<string>  $dates
     * @return array{0: int, 1: list<string>}
     */
    public function withoutCancelled(Activity $a, int $amount, array $dates): array
    {
        if (! CourseMonths::applies($a) || $dates === []) {
            return [$amount, $dates];
        }
        $cancelled = array_column(array_filter(LessonException::forActivity($a->id), static fn (array $e): bool => $e['action'] === 'cancel'), 'date');
        $kept = array_values(array_diff($dates, $cancelled));

        return [(int) round($amount * count($kept) / count($dates)), $kept];
    }

    /** Il primo giorno pagato nel mese da chi ha fatto la prova a metà mese, o null. */
    public function since(Activity $a, ?string $personId, string $month): ?string
    {
        if ($personId === null) {
            return null;
        }
        $from = Enrollment::query()->where('activity_id', $a->id)->where('person_id', $personId)->value('trial_from');
        $from = is_string($from) ? substr($from, 0, 10) : null;

        return $from !== null && str_starts_with($from, $month) ? $from : null;
    }

    /**
     * Quanto si restituisce di un incasso dell'attività (centesimi).
     *
     * @param  Context|null  $ctx
     */
    public function refundCents(Activity $a, int $amount, ?string $sessionId, ?string $month, ?string $personId, ?array $ctx = null): int
    {
        $ctx ??= $this->for($a);
        $dates = $month !== null && preg_match('/^\d{4}-\d{2}$/', $month) === 1 ? $this->monthDates($a, $month) : [];
        if (Fruition::fruited($sessionId, $month, $ctx)) {
            [$amount, $dates] = $this->withoutCancelled($a, $amount, $dates);
        }

        return Fruition::refundCents($amount, $sessionId, $month, $ctx, $dates, $month !== null ? $this->since($a, $personId, $month) : null);
    }
}
