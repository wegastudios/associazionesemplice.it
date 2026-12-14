<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\Members;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * «Riproponi» (piano turni del 4/12/2026, PR 2; come ActivityCopy del plugin): una nuova edizione di un corso o di un evento
 * con gli stessi dati (contributi, listini, referente, regole, luogo, risorsa, orario), in un nuovo anno delle attività
 * (corsi) o in una nuova data (eventi). Iscrizioni, prenotazioni, incassi, presenze e lezioni spostate non si copiano: la
 * nuova attività parte vuota.
 */
final class ActivityCopy
{
    public function __construct(
        private readonly ActivityService $activities,
        private readonly SessionService $sessions,
        private readonly Members $members,
        private readonly AuditLog $audit,
        private readonly DatabaseManager $db,
        private readonly OrgContext $context,
    ) {}

    /**
     * I valori proposti nel modulo: per i corsi l'anno dopo, per gli eventi la data dell'anno dopo (o la prima utile).
     *
     * @return array{year: string, years: list<string>, date: string|null, start: string|null, end: string|null, location: string|null, capacity: int|null}
     */
    public function proposal(Activity $a, ?string $today = null): array
    {
        $today ??= now('Europe/Rome')->toDateString();
        $year = $this->activities->year($a);
        $next = $this->members->socialYearInfo($year['next']);
        $years = [$year['label'], $year['next']];
        if ($next !== null) {
            $years[] = $next['next'];
        }
        $last = $this->lastSession($a);
        $old = $a->kind === ActivityKind::Event ? $a->starts_on?->format('Y-m-d') : ($a->kind === ActivityKind::Recurring ? $this->firstSession($a)?->session_date->format('Y-m-d') : null);

        return [
            'year' => $year['next'],
            'years' => $years,
            'date' => $old === null ? null : self::suggestDate($old, $today),
            'start' => $last?->start_time,
            'end' => $last?->end_time,
            'location' => $last->location ?? $a->location,
            'capacity' => $last?->capacity,
        ];
    }

    /**
     * Crea la nuova edizione. Corso: 'social_year' (obbligatorio), 'starts_on' e 'ends_on' (vuoti = quelli di prima spostati
     * di settimane intere). Evento: 'date' (obbligatoria). Evento con prenotazioni: 'date' = la nuova prima data, le altre si
     * spostano dello stesso numero di giorni. Per tutti: 'name' per cambiare il nome.
     *
     * @param  array<mixed>  $in
     *
     * @throws ActivityError
     */
    public function duplicate(string $id, array $in): Activity
    {
        $a = $this->activities->find($id);
        $name = is_string($in['name'] ?? null) ? trim($in['name']) : '';
        $data = [
            'name' => $name !== '' ? $name : $a->name,
            'kind' => $a->kind->value,
            'billing' => $a->billing->value,
            'fee_cents' => $a->fee_cents,
            'guest_fee_cents' => $a->guest_fee_cents,
            'vat_rate' => $a->vat_rate,
            'instructor_person_id' => $a->instructor_person_id,
            'weekdays' => $a->weekdays,
            'location' => $a->location,
            'sport' => $a->sport,
            'discipline' => $a->discipline,
            'notes' => $a->notes,
            'price_lists' => $a->price_lists,
            'resource_id' => $a->resource_id,
            'no_resource' => $a->no_resource,
            'occupy_on_booking' => $a->occupy_on_booking,
            'trial_days' => $a->trial_days,
            'first_month' => $a->first_month,
            'credit_price' => $a->credit_price,
            'red_days' => $a->red_days,
            // Turni (PR 4 e 5): si copiano le impostazioni, mai i turni assegnati o prenotati.
            'slot_minutes' => $a->slot_minutes,
            'slot_mode' => $a->slot_mode,
            'slot_seats' => $a->slot_seats,
        ];
        if ($a->fund_mode !== null) {
            $data += ['fund_mode' => $a->fund_mode, 'fund_value' => $a->fund_value];
        }
        $sessions = [];
        if ($a->kind === ActivityKind::Course) {
            $data += $this->courseDates($a, $in);
        } else {
            $date = self::date($in['date'] ?? null) ?? throw new ActivityError('Scegli la data della nuova edizione.');
            $data['social_year'] = $this->members->socialYearLabel($date);
            if ($a->kind === ActivityKind::Event) {
                $span = $a->starts_on !== null && $a->ends_on !== null ? self::days($a->starts_on->format('Y-m-d'), $a->ends_on->format('Y-m-d')) : 0;
                $data += ['starts_on' => $date, 'ends_on' => $span > 0 ? self::shift($date, $span) : null];
            } else {
                $sessions = $this->shiftedSessions($a, $date, $data['social_year']);
            }
        }

        return $this->db->connection($this->context->require()->connection)->transaction(function () use ($a, $data, $sessions): Activity {
            $new = $this->activities->save(null, $data);
            foreach ($sessions as $s) {
                $this->sessions->addDates($new->id, $s['date'], null, false, $s['start'], $s['end'], $s['location'], $s['capacity'], $s['end_date'], true);
            }
            $this->audit->record('activity.duplicated', 'app.activities', $new->id, ['from' => $a->id, 'social_year' => $new->social_year]);

            return $new;
        });
    }

    /**
     * Date e orario del corso nel nuovo anno: si spostano di settimane intere, così i giorni della settimana restano gli
     * stessi; nulla va oltre la fine dell'anno nuovo.
     *
     * @param  array<mixed>  $in
     * @return array<string, mixed>
     */
    private function courseDates(Activity $a, array $in): array
    {
        $label = is_string($in['social_year'] ?? null) ? $in['social_year'] : '';
        $new = $this->members->socialYearInfo($label) ?? throw new ActivityError('Scegli l\'anno delle attività del nuovo corso.');
        $old = $this->activities->year($a);
        $oldFrom = $a->starts_on?->format('Y-m-d');
        $given = self::date($in['starts_on'] ?? null);
        if ($given !== null) {
            $from = $given;
        } elseif ($oldFrom !== null) {
            $from = self::shift($oldFrom, self::weeks($old['start'], $new['start']));
            while ($from < $new['start']) {
                $from = self::shift($from, 7);
            }
        } else {
            $from = $new['start'];
        }
        if ($from < $new['start'] || $from > $new['end']) {
            throw new ActivityError('L\'inizio del nuovo corso dev\'essere nell\'anno delle attività '.$new['label'].'.');
        }
        $days = self::weeks($oldFrom ?? $old['start'], $from);
        $ends = self::date($in['ends_on'] ?? null);
        if ($ends === null && $a->ends_on !== null) {
            $ends = min(self::shift($a->ends_on->format('Y-m-d'), $days), $new['end']);
            $ends = $ends < $from ? null : $ends;
        }
        $schedule = [];
        foreach ($a->schedule as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rowFrom = self::date($row['from'] ?? null);
            $rowUntil = self::date($row['until'] ?? null);
            $rowFrom = $rowFrom === null ? null : self::shift($rowFrom, $days);
            $rowUntil = $rowUntil === null ? null : min(self::shift($rowUntil, $days), $new['end']);
            if (($rowFrom !== null && $rowFrom > $new['end']) || ($rowUntil !== null && $rowUntil < $new['start']) || ($rowFrom !== null && $rowUntil !== null && $rowUntil < $rowFrom)) {
                continue; // la fascia cade fuori dal nuovo anno
            }
            $schedule[] = ['day' => $row['day'] ?? null, 'start' => $row['start'] ?? null, 'end' => $row['end'] ?? null, 'from' => $rowFrom, 'until' => $rowUntil];
        }

        return [
            'social_year' => $new['label'],
            'starts_on' => $oldFrom !== null || $given !== null ? $from : null,
            'ends_on' => $ends,
            'schedule' => $schedule,
        ];
    }

    /**
     * Le date dell'evento con prenotazioni spostate tutte dello stesso numero di giorni; tutte nell'anno della prima.
     *
     * @return list<array{date: string, end_date: string|null, start: string|null, end: string|null, location: string|null, capacity: int|null}>
     */
    private function shiftedSessions(Activity $a, string $date, string $label): array
    {
        $old = ActivitySession::query()->where('activity_id', $a->id)->whereNull('cancelled_at')->orderBy('session_date')->orderBy('start_time')->get();
        $first = $old->first() ?? throw new ActivityError('L\'evento non ha date da riproporre.');
        $days = self::days($first->session_date->format('Y-m-d'), $date);
        $year = $this->members->socialYearInfo($label) ?? throw new ActivityError('Anno delle attività non valido.');
        $out = [];
        foreach ($old as $s) {
            $when = self::shift($s->session_date->format('Y-m-d'), $days);
            $until = $s->end_date === null ? null : self::shift($s->end_date->format('Y-m-d'), $days);
            if ($when > $year['end'] || ($until ?? $when) > $year['end']) {
                throw new ActivityError('La data del '.date('d/m/Y', (int) strtotime($when)).' è fuori dall\'anno delle attività '.$label.': scegli una prima data più vicina, o riproponi l\'evento due volte.');
            }
            $out[] = ['date' => $when, 'end_date' => $until, 'start' => $s->start_time, 'end' => $s->end_time, 'location' => $s->location, 'capacity' => $s->capacity];
        }

        return $out;
    }

    private function firstSession(Activity $a): ?ActivitySession
    {
        return ActivitySession::query()->where('activity_id', $a->id)->whereNull('cancelled_at')->orderBy('session_date')->first();
    }

    private function lastSession(Activity $a): ?ActivitySession
    {
        return ActivitySession::query()->where('activity_id', $a->id)->whereNull('cancelled_at')->orderByDesc('session_date')->first();
    }

    /** La stessa data dell'anno dopo (stesso giorno della settimana) se è futura, altrimenti il primo stesso giorno tra almeno una settimana. */
    public static function suggestDate(string $old, string $today): string
    {
        $cand = self::shift($old, 364);
        if ($cand >= $today) {
            return $cand;
        }
        $from = self::shift($today, 7);
        $weeks = (int) ceil(self::days($old, $from) / 7);

        return self::shift($old, 7 * $weeks);
    }

    /** I giorni tra due date arrotondati a settimane intere. */
    public static function weeks(string $from, string $to): int
    {
        return 7 * (int) round(self::days($from, $to) / 7);
    }

    public static function shift(string $date, int $days): string
    {
        return CarbonImmutable::parse($date, 'UTC')->addDays($days)->format('Y-m-d');
    }

    /** Giorni da una data all'altra (negativi se $to viene prima), a mezzogiorno UTC: nessun fuso orario di mezzo. */
    public static function days(string $from, string $to): int
    {
        return (int) round(((int) strtotime($to.' 12:00:00 UTC') - (int) strtotime($from.' 12:00:00 UTC')) / 86400);
    }

    private static function date(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : null;
    }
}
