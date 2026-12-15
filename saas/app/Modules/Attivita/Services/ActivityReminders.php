<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\AreaSoci\Contracts\MemberNotifications;
use App\Modules\Attivita\Jobs\SendActivityReminder;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\CourseSlot;
use App\Modules\Attivita\Rules\CourseSlots;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\ReminderKinds;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Promemoria «domani» (piano turni, PR 7; dal Reminders::events del plugin): il giorno prima, un'email per ogni data prenotata
 * di un evento (con il turno, se l'evento è a turni) e per ogni lezione in cui la persona ha prenotato il turno (corsi con il
 * turno da prenotare). Per il turno fisso no: sarebbe un'email ogni settimana. Vale con la spunta dei promemoria dell'ente
 * (la stessa delle scadenze di tessere e certificati) e, per ora, solo con l'interruttore «shifts» (Audit, 4/12/2026).
 * Una sola email per persona e data (tabella app.reminders); per un minore o un ospite senza email scrive al tutore o a chi
 * l'ha portato. Nel lavoro in coda solo identificativi: testo e indirizzo si ricavano al momento dell'invio.
 */
final readonly class ActivityReminders
{
    /** La spunta dei promemoria dell'ente (Soci\Services\ReminderService::ENABLED). */
    public const ENABLED = 'soci.reminders_enabled';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private Features $features,
        private SessionService $sessions,
        private CourseSlotService $slots,
        private MemberNotifications $push,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->get(self::ENABLED, false) === true && ReminderKinds::on($this->settings, ReminderKinds::EVENTS) && $this->features->enabled(Feature::Shifts);
    }

    /** @return array{event: int, lesson: int} */
    public function run(string $today, bool $send = true): array
    {
        $tomorrow = self::tomorrow($today);
        $counts = ['event' => 0, 'lesson' => 0];
        foreach ($this->eventBookings($tomorrow) as $r) {
            if ($this->deliver($r['person_id'], 'event', $r['session_id'], $today, $send)) {
                $counts['event']++;
            }
        }
        foreach ($this->lessonBookings($tomorrow) as $r) {
            if ($this->deliver($r['person_id'], 'lesson', $r['activity_id'].'|'.$tomorrow, $today, $send)) {
                $counts['lesson']++;
            }
        }

        return $counts;
    }

    /** Manda il promemoria (dal lavoro in coda), se la prenotazione c'è ancora. */
    public function sendQueued(string $personId, string $kind, string $ref, string $today): void
    {
        if ($kind === CourseDueReminders::KIND) {
            app(CourseDueReminders::class)->send($personId, $ref);

            return;
        }
        $to = $this->recipient($personId);
        $text = $kind === 'event' ? $this->eventText($personId, $ref, self::tomorrow($today)) : $this->lessonText($personId, $ref, self::tomorrow($today));
        if ($to === null || $text === null) {
            return;
        }
        [$subject, $line] = $text;
        $who = $to['about'] !== '' ? 'di '.$to['about'].' ' : '';
        ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
        // Siamo già dentro un lavoro in coda: la posta parte subito.
        Notification::route('mail', $to['email'])->notifyNow(new GroupBookingNotification($subject, 'Ciao '.$to['first_name'].',', [str_replace('{who}', $who, $line)], $area, $org));
        rescue(fn (): int => $this->push->notify([$personId], $subject, str_replace('{who}', $who, $line), '/area/eventi'));
    }

    /** Toglie la prenotazione di un promemoria non partito, così il giro successivo può riprovare. */
    public function releaseClaim(string $personId, string $kind, string $ref): void
    {
        $this->connection()->table('app.reminders')->where('person_id', $personId)->where('kind', $kind)->where('ref', $ref)->delete();
    }

    private function deliver(string $personId, string $kind, string $ref, string $today, bool $send): bool
    {
        if ($this->recipient($personId) === null || $this->connection()->table('app.reminders')->where('person_id', $personId)->where('kind', $kind)->where('ref', $ref)->exists()) {
            return false;
        }
        if (! $send) {
            return true;
        }
        // Prima si prenota l'invio (chiave unica): due giri in parallelo non mandano due email.
        $claimed = $this->connection()->table('app.reminders')->insertOrIgnore([
            'org_id' => $this->context->require()->id, 'person_id' => $personId, 'kind' => $kind, 'ref' => $ref,
        ]);
        if ($claimed === 0) {
            return false;
        }
        try {
            SendActivityReminder::dispatch($this->context->require()->id, $personId, $kind, $ref, $today);
        } catch (Throwable $e) {
            $this->releaseClaim($personId, $kind, $ref);
            report($e);

            return false;
        }

        return true;
    }

    /** @return list<array{person_id: string, session_id: string}> le prenotazioni delle date di domani */
    private function eventBookings(string $date): array
    {
        $out = [];
        foreach ($this->connection()->table('app.session_bookings as b')
            ->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->where('b.status', 'booked')->whereNull('b.declined_at')->whereNull('s.cancelled_at')->whereNull('a.archived_at')
            ->where('s.session_date', $date)->orderBy('s.start_time')->get(['b.person_id', 'b.session_id']) as $r) {
            if (is_string($r->person_id ?? null) && is_string($r->session_id ?? null)) {
                $out[] = ['person_id' => $r->person_id, 'session_id' => $r->session_id];
            }
        }

        return $out;
    }

    /** @return list<array{person_id: string, activity_id: string}> i turni prenotati delle lezioni di domani */
    private function lessonBookings(string $date): array
    {
        $out = [];
        foreach (CourseSlot::query()->where('lesson_date', $date)->whereNull('voided_at')->orderBy('slot_start')->get(['person_id', 'activity_id']) as $r) {
            $out[] = ['person_id' => $r->person_id, 'activity_id' => $r->activity_id];
        }

        return $out;
    }

    /** @return array{0: string, 1: string}|null oggetto e riga, con {who} al posto di «di Nome » */
    private function eventText(string $personId, string $sessionId, string $date): ?array
    {
        $r = $this->connection()->table('app.session_bookings as b')
            ->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->where('b.session_id', $sessionId)->where('b.person_id', $personId)->where('b.status', 'booked')->whereNull('b.declined_at')
            ->whereNull('s.cancelled_at')->where('s.session_date', $date)
            ->first(['a.name', 'a.slot_minutes', 'a.location as a_location', 's.start_time', 's.end_time', 's.location']);
        if ($r === null) {
            return null;
        }
        $name = self::str($r, 'name');
        $start = self::str($r, 'start_time');
        $end = self::str($r, 'end_time');
        $where = self::str($r, 'location') !== '' ? self::str($r, 'location') : self::str($r, 'a_location');
        $time = $start === '' ? '' : (is_numeric($r->slot_minutes ?? null) && (int) $r->slot_minutes > 0 && $end !== '' ? ' nel tuo turno dalle '.$start.' alle '.$end : ' alle '.$start);

        return ['Domani: '.$name, 'ti ricordiamo la prenotazione {who}per «'.$name.'» di domani, '.self::day($date).$time.($where !== '' ? ', '.$where : '')
            .'. Se non puoi venire, annulla dall\'area soci, se l\'evento lo permette.'];
    }

    /** @return array{0: string, 1: string}|null */
    private function lessonText(string $personId, string $ref, string $date): ?array
    {
        [$activityId, $day] = array_pad(explode('|', $ref, 2), 2, '');
        $start = CourseSlot::query()->where('activity_id', $activityId)->where('person_id', $personId)->where('lesson_date', $date)->whereNull('voided_at')->value('slot_start');
        $a = Activity::query()->whereKey($activityId)->whereNull('archived_at')->first();
        if ($day !== $date || ! is_string($start) || $a === null || ! CourseSlotService::on($a) || CourseSlotService::mode($a) !== CourseSlots::WEEKLY) {
            return null;
        }
        // La lezione c'è ancora (non annullata, orario non cambiato): il turno è tra quelli del giorno.
        $slot = null;
        foreach ($this->slots->daySlots($a, $date) as $s) {
            if ($s['start'] === $start) {
                $slot = $s;
            }
        }
        if ($slot === null) {
            return null;
        }

        return ['Domani: '.$a->name, 'ti ricordiamo il turno {who}del corso «'.$a->name.'» di domani, '.self::day($date).', dalle '.$slot['start'].' alle '.$slot['end']
            .($a->location !== null && $a->location !== '' ? ', '.$a->location : '').'. Se non puoi venire, togli il turno dall\'area soci.'];
    }

    /**
     * A chi scrivere: la persona, se ha l'email; senza, il tutore (minore) o chi l'ha portata (ospite), con il nome della persona.
     *
     * @return array{email: string, first_name: string, about: string}|null
     */
    public function recipient(string $personId): ?array
    {
        $p = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->whereNull('left_on')
            ->first(['first_name', 'email', 'host_person_id']);
        if ($p === null) {
            return null;
        }
        if (filter_var(self::str($p, 'email'), FILTER_VALIDATE_EMAIL) !== false) {
            return ['email' => self::str($p, 'email'), 'first_name' => self::str($p, 'first_name'), 'about' => ''];
        }
        $guardian = $this->connection()->table('app.guardians')->where('person_id', $personId)->orderByDesc('is_operative')->value('guardian_person_id');
        $other = is_string($guardian) ? $guardian : (self::str($p, 'host_person_id') !== '' ? self::str($p, 'host_person_id') : null);
        $g = $other === null ? null : $this->connection()->table('app.people')->where('id', $other)->whereNull('deleted_at')->whereNull('anonymized_at')->first(['first_name', 'email']);

        return $g !== null && filter_var(self::str($g, 'email'), FILTER_VALIDATE_EMAIL) !== false
            ? ['email' => self::str($g, 'email'), 'first_name' => self::str($g, 'first_name'), 'about' => self::str($p, 'first_name')]
            : null;
    }

    private static function tomorrow(string $today): string
    {
        return date('Y-m-d', (int) strtotime($today.' 12:00:00 UTC +1 day'));
    }

    private static function day(string $date): string
    {
        return substr($date, 8, 2).'/'.substr($date, 5, 2).'/'.substr($date, 0, 4);
    }

    private static function str(object $row, string $key): string
    {
        $v = get_object_vars($row)[$key] ?? null;

        return is_string($v) ? $v : '';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
