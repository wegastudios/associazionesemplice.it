<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\BookingTickets;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Rules\CancelPolicy;
use App\Modules\Attivita\Rules\Ics;
use App\Modules\Attivita\Rules\SessionRules;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;

/** Le attività viste dall'area soci (vedi il contratto). */
final readonly class MemberActivitiesService implements MemberActivities
{
    public const DAYS_AHEAD = 60;

    /** Prenotazione a pagamento di un evento non annullabile: il socio non la annulla né la sposta da solo (decisione del 7/12/2026). */
    public const NOT_SELF_SERVICE = 'Per questo evento la prenotazione non si annulla e non si sposta da soli: per annullarla o cambiare data scrivi alla segreteria.';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ActivityService $activities,
        private SessionService $sessions,
        private ActivityVat $vat,
        private AuditLog $audit,
        private OrgContacts $contacts,
        private CourseSlotService $slots,
        private OrgSettings $settings,
    ) {}

    public function enrollments(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $byActivity = [];
        foreach (Enrollment::query()->whereIn('person_id', $personIds)->get(['activity_id', 'person_id']) as $e) {
            $byActivity[$e->activity_id][] = $e->person_id;
        }
        $out = [];
        foreach (Activity::query()->whereIn('id', array_keys($byActivity))->whereNull('archived_at')->orderByDesc('social_year')->orderBy('name')->get() as $a) {
            foreach ($this->activities->status($a) as $s) {
                if (in_array($s['person_id'], $byActivity[$a->id], true)) {
                    $out[] = [
                        'person_id' => $s['person_id'], 'activity' => $a->name, 'kind' => $a->kind->label(),
                        'from' => ActivityService::monthLabel($s['start_month']), 'to' => $s['end_month'] === null ? null : ActivityService::monthLabel($s['end_month']),
                        'due' => $s['summary']['total_due'], 'paid' => $s['summary']['total_paid'], 'regular' => $s['summary']['regular'],
                    ];
                }
            }
        }

        return $out;
    }

    public function upcoming(string $personId): array
    {
        $today = now('Europe/Rome')->toDateString();
        $until = now('Europe/Rome')->addDays(self::DAYS_AHEAD)->toDateString();
        $activities = Activity::query()->where('kind', 'recurring')->whereNull('archived_at')->get()->keyBy('id');
        if ($activities->isEmpty()) {
            return [];
        }
        $sessions = ActivitySession::query()->whereIn('activity_id', $activities->keys())->whereNull('cancelled_at')
            ->where('session_date', '<=', $until)->whereRaw('coalesce(end_date, session_date) >= ?', [$today])->orderBy('session_date')->orderBy('start_time')->limit(200)->get();
        $ids = array_values($sessions->map(static fn (ActivitySession $s): string => $s->id)->all());
        if ($ids === []) {
            return [];
        }
        $c = $this->db->connection($this->context->require()->connection);
        $taken = [];
        foreach ($c->table('app.session_bookings')->whereIn('session_id', $ids)->where('status', 'booked')->groupBy('session_id')->selectRaw('session_id, count(*) AS n')->get() as $r) {
            if (is_string($r->session_id ?? null)) {
                $taken[$r->session_id] = is_numeric($r->n ?? null) ? (int) $r->n : 0;
            }
        }
        $mine = SessionBooking::query()->whereIn('session_id', $ids)->where('person_id', $personId)->where('status', 'booked')->get()->keyBy('session_id');
        $paid = $this->sessions->settled(array_values($mine->map(static fn (SessionBooking $b): string => $b->id)->all()));
        $waiting = $c->table('app.session_waitlist')->whereIn('session_id', $ids)->where('person_id', $personId)->where('status', 'waiting')->pluck('session_id')->all();

        $out = [];
        foreach ($sessions as $s) {
            $a = $activities->get($s->activity_id);
            if (! $a instanceof Activity) {
                continue;
            }
            $b = $mine->get($s->id);
            $out[] = [
                'session_id' => $s->id, 'activity_id' => $a->id, 'activity' => $a->name, 'date' => $s->session_date->format('Y-m-d'), 'end_date' => $s->end_date?->format('Y-m-d'),
                'ongoing' => $s->end_date !== null && $s->session_date->format('Y-m-d') <= $today,
                'closed' => $s->end_date !== null && $s->session_date->format('Y-m-d') <= $today,
                'start' => $s->start_time, 'end' => $s->end_time, 'location' => $s->location ?? $a->location, 'capacity' => $s->capacity, 'slotted' => $a->slot_minutes > 0,
                'free' => SessionRules::free($s->capacity, $taken[$s->id] ?? 0, $a->slot_mode === 'single'), 'booking_id' => $b instanceof SessionBooking ? $b->id : null,
                'waiting' => in_array($s->id, $waiting, true), 'fee' => $b instanceof SessionBooking ? $b->fee_due_cents : $this->vat->gross($a, $a->fee_cents),
                'paid' => $b instanceof SessionBooking ? ($paid[$b->id] ?? 0) : 0,
                // Prenotata da un altro socio e non ancora confermata: si conferma o ci si toglie (il contributo è di chi ha prenotato).
                'by_other' => $byOther = $b instanceof SessionBooking && $b->confirmed_at === null && $this->sessions->forAnotherMember($b),
                'owed_by_another' => $b instanceof SessionBooking && $b->booked_by !== null && $b->booked_by !== $personId,
                // Il socio annulla o sposta da solo solo se è previsto (decisione del 7/12/2026, come il plugin): gratuita fino
                // all'inizio; a pagamento solo se l'evento è «annullabile», entro il termine (Rules\CancelPolicy).
                'cancellable' => ! $byOther && $b instanceof SessionBooking && $b->package_of === null && $b->package_entries <= 1 && $b->price_list === null
                    && $this->policy($b, $s, $a)['allowed'],
                // «Cedi il posto» (dal plugin): anche a pagamento e fuori dai termini per annullare, finché l'evento non è iniziato.
                'transferable' => ! $byOther && $b instanceof SessionBooking && $b->package_of === null && $b->package_entries <= 1 && $b->price_list === null
                    && CancelPolicy::canTransfer($s->session_date->format('Y-m-d'), $s->start_time, now('Europe/Rome')->toDateTimeImmutable()),
                'cancel_note' => $b instanceof SessionBooking && ! $byOther ? CancelPolicy::message($this->policy($b, $s, $a)) : null,
                // Biglietto QR: se l'evento lo prevede e la prenotazione è confermata.
                'ticket' => $a->ticket_qr && $b instanceof SessionBooking && ! $byOther,
                // Cambia data o turno (dal plugin 1.4.2): con le stesse regole, verso le date prenotabili con posto.
                'moves' => $b instanceof SessionBooking && ! $byOther && $this->policy($b, $s, $a)['allowed'] ? $this->sessions->moveTargets($b->id, true) : [],
            ];
        }

        return $out;
    }

    public function book(string $sessionId, string $personId): void
    {
        $this->assertBookable($sessionId);
        $this->sessions->book($sessionId, $personId);
    }

    public function cancel(string $bookingId, string $personId): array
    {
        $b = $this->sessions->booking($bookingId);
        if ($b->person_id !== $personId || $b->status !== 'booked') {
            throw new ActivityError('Prenotazione non trovata.');
        }
        if ($b->package_of !== null || $b->package_entries > 1 || $b->price_list !== null) {
            throw new ActivityError('Questa prenotazione fa parte di un listino o di un pacchetto: per annullarla scrivi alla segreteria.');
        }
        $s = $this->sessions->session($b->session_id);
        $a = $this->activities->find($s->activity_id);
        $eval = $this->policy($b, $s, $a);
        if (! $eval['allowed']) {
            throw new ActivityError(CancelPolicy::message($eval));
        }
        $paid = $this->sessions->paid([$b->id])[$b->id] ?? 0;
        $in = $this->sessions->cancelBooking($b->id);
        if ($paid > 0) {
            // Evento annullabile già pagato: la restituzione la registra la segreteria (come nel plugin, nessun rimborso automatico).
            $this->notifyOffice('Contributo da restituire: '.$a->name, 'La prenotazione di '.$this->sessions->participantLabel($b).' per «'.$a->name.'» del '.$s->session_date->format('d/m/Y')
                .' è stata annullata dall\'area soci, entro i termini. Contributo già versato: '.Money::format($paid).'.');
        }

        return $in;
    }

    /**
     * Si può annullare o spostare da soli (come il plugin, CancelPolicy): gratuita fino all'inizio; a pagamento solo se l'evento è
     * «annullabile», entro il termine.
     *
     * @return array{allowed: bool, reason: string, deadline: DateTimeImmutable|null}
     */
    private function policy(SessionBooking $b, ActivitySession $s, Activity $a): array
    {
        return CancelPolicy::evaluate($b->fee_due_cents, $a->cancellable, $a->cancel_policy ?? CancelPolicy::orgDefault($this->settings->get(CancelPolicy::SETTING)), $s->session_date->format('Y-m-d'), $s->start_time, now('Europe/Rome')->toDateTimeImmutable());
    }

    private function notifyOffice(string $subject, string $line): void
    {
        $office = $this->contacts->all()['email'] ?? null;
        if (is_string($office) && filter_var($office, FILTER_VALIDATE_EMAIL) !== false) {
            ['name' => $org] = $this->sessions->orgForMail();
            Notification::route('mail', $office)->notify(new GroupBookingNotification($subject, 'Ciao,', [$line], null, $org));
        }
    }

    /**
     * L'altro socio si toglie da una prenotazione fatta per lui (dal plugin, decline_booking): si può fino all'inizio, senza le
     * regole di annullamento; per quella data nessun altro socio potrà più prenotarlo. Avvisa chi aveva prenotato e, se il
     * contributo era già versato, la segreteria (nessun rimborso automatico).
     */
    public function decline(string $bookingId, string $personId): void
    {
        $b = $this->sessions->booking($bookingId);
        if ($b->person_id !== $personId || $b->status !== 'booked' || $b->confirmed_at !== null || ! $this->sessions->forAnotherMember($b)) {
            throw new ActivityError('Prenotazione non trovata.');
        }
        $s = $this->sessions->session($b->session_id);
        if ($this->started($s)) {
            throw new ActivityError('L\'evento è già iniziato.');
        }
        $paid = $this->sessions->paid([$b->id])[$b->id] ?? 0;
        $label = $this->sessions->payerLabel($b);
        $booker = (string) $b->booked_by;
        $this->db->connection($this->context->require()->connection)->transaction(function () use ($b): void {
            SessionBooking::query()->whereKey($b->id)->where('status', 'booked')->whereNull('confirmed_at')->update(['declined_at' => now()]);
            $this->sessions->cancelBooking($b->id);
        });
        $this->audit->record('booking.declined', 'app.activities', $s->activity_id, ['session' => $s->id, 'person_id' => $personId]);

        $a = $this->activities->find($s->activity_id);
        $what = "«{$a->name}» del ".$s->session_date->format('d/m/Y');
        $this->notifyPerson($booker, 'Prenotazione annullata: '.$a->name, [
            "la prenotazione per {$label}, {$what}, è stata annullata dalla persona interessata.",
            $paid > 0 ? 'Per il contributo già versato scrivi alla segreteria.' : 'Non devi pagare il contributo per questa persona.',
        ]);
        if ($paid > 0) {
            $office = $this->contacts->all()['email'] ?? null;
            $bookerName = $this->name($booker);
            if (is_string($office) && filter_var($office, FILTER_VALIDATE_EMAIL) !== false) {
                ['name' => $org] = $this->sessions->orgForMail();
                Notification::route('mail', $office)->notify(new GroupBookingNotification('Contributo da verificare: '.$a->name, 'Ciao,', [
                    "La prenotazione per {$label}, {$what}, è stata annullata dalla persona interessata. Contributo già versato: ".Money::format($paid).". A pagarlo era chi ha prenotato ({$bookerName}).",
                ], null, $org));
            }
        }
    }

    /** L'altro socio conferma la prenotazione fatta per lui: diventa sua, il contributo resta a chi l'ha fatta. */
    public function confirmForMe(string $bookingId, string $personId): void
    {
        $b = $this->sessions->booking($bookingId);
        if ($b->person_id !== $personId || $b->status !== 'booked' || $b->confirmed_at !== null || ! $this->sessions->forAnotherMember($b)) {
            throw new ActivityError('Prenotazione non trovata.');
        }
        $s = $this->sessions->session($b->session_id);
        if ($this->started($s)) {
            throw new ActivityError('L\'evento è già iniziato.');
        }
        SessionBooking::query()->whereKey($b->id)->where('status', 'booked')->whereNull('confirmed_at')->update(['confirmed_at' => now()]);
        $this->audit->record('booking.confirmed', 'app.activities', $s->activity_id, ['session' => $s->id, 'person_id' => $personId]);
    }

    /**
     * Chi ha prenotato per un altro socio annulla (finché l'altro non ha confermato), con le regole normali di annullamento.
     * L'altro socio riceve un'email.
     */
    public function cancelForOther(string $bookingId, string $bookerId): void
    {
        $b = $this->sessions->booking($bookingId);
        if ($b->booked_by !== $bookerId || $b->status !== 'booked' || $b->confirmed_at !== null || ! $this->sessions->forAnotherMember($b)) {
            throw new ActivityError('Prenotazione non trovata.');
        }
        if ($this->sessions->paid([$b->id]) !== []) {
            throw new ActivityError('Questa prenotazione è già pagata: per annullarla scrivi alla segreteria.');
        }
        $s = $this->sessions->session($b->session_id);
        if ($s->session_date->format('Y-m-d') <= now('Europe/Rome')->toDateString()) {
            throw new ActivityError('Si può annullare fino al giorno prima: per questa data scrivi alla segreteria.');
        }
        $this->sessions->cancelBooking($b->id);
        $a = $this->activities->find($s->activity_id);
        $this->notifyPerson($b->person_id, 'Prenotazione annullata: '.$a->name, [
            "la prenotazione fatta per te per «{$a->name}» del ".$s->session_date->format('d/m/Y').' è stata annullata da chi l\'aveva fatta.',
        ]);
    }

    public function calendar(string $personId): string
    {
        $today = now('Europe/Rome')->toDateString();
        $until = now('Europe/Rome')->addDays(self::DAYS_AHEAD)->toDateString();
        $c = $this->db->connection($this->context->require()->connection);
        $events = [];
        foreach ($c->table('app.session_bookings as b')
            ->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->where('b.person_id', $personId)->where('b.status', 'booked')->whereNull('b.declined_at')->whereNull('s.cancelled_at')->whereNull('a.archived_at')
            ->where('s.session_date', '<=', $until)->whereRaw('coalesce(s.end_date, s.session_date) >= ?', [$today])
            ->get(['b.session_id', 'a.name', 'a.slot_minutes', 'a.location as a_location', 's.session_date', 's.end_date', 's.start_time', 's.end_time', 's.location']) as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): ?string => is_string($v[$k] ?? null) && $v[$k] !== '' ? $v[$k] : null;
            $start = $s('start_time') === null ? null : substr($s('start_time'), 0, 5);
            $end = $s('end_time') === null ? null : substr($s('end_time'), 0, 5);
            $events[] = ['uid' => 'data-'.$s('session_id').'@associazionesemplice.it', 'summary' => (string) $s('name'), 'date' => substr((string) $s('session_date'), 0, 10),
                'end_date' => $s('end_date') === null ? null : substr($s('end_date'), 0, 10), 'start' => $start, 'end' => $end, 'location' => $s('location') ?? $s('a_location'),
                'description' => is_numeric($v['slot_minutes'] ?? null) && (int) $v['slot_minutes'] > 0 && $start !== null ? 'Il tuo turno: '.$start.($end !== null ? '–'.$end : '') : null];
        }
        // Lezioni dei corsi in cui la persona ha un turno (fisso o prenotato).
        $courses = Enrollment::query()->where('person_id', $personId)->whereRaw('(end_month IS NULL OR end_month >= ?)', [substr($today, 0, 7)])->pluck('activity_id')->all();
        foreach (Activity::query()->whereIn('id', $courses)->whereNull('archived_at')->get() as $a) {
            foreach ($this->slots->personLessons($a, $personId, $today, $until) as $l) {
                $events[] = ['uid' => 'lezione-'.$a->id.'-'.$l['date'].'@associazionesemplice.it', 'summary' => $a->name, 'date' => $l['date'], 'start' => $l['start'], 'end' => $l['end'],
                    'location' => $a->location, 'description' => 'Il tuo turno: '.$l['start'].'–'.$l['end']];
            }
        }
        usort($events, static fn (array $x, array $y): int => [$x['date'], $x['start'] ?? ''] <=> [$y['date'], $y['start'] ?? '']);
        $org = $this->sessions->orgForMail()['name'];

        return Ics::calendar(($org !== '' ? $org.' — ' : '').'Prenotazioni e turni', $events, 'Europe/Rome', gmdate('Ymd\THis\Z'));
    }

    public function ticket(string $bookingId, string $personId): array
    {
        $b = SessionBooking::query()->find($bookingId);
        if (! $b instanceof SessionBooking || $b->person_id !== $personId || $b->status !== 'booked' || $b->declined_at !== null) {
            throw new ActivityError('Prenotazione non trovata.');
        }
        $s = ActivitySession::query()->find($b->session_id);
        $a = $s instanceof ActivitySession ? Activity::query()->find($s->activity_id) : null;
        if (! $s instanceof ActivitySession || ! $a instanceof Activity || ! $a->ticket_qr || $s->cancelled_at !== null) {
            throw new ActivityError('Per questa prenotazione non c\'è il biglietto QR.');
        }
        if ($b->confirmed_at === null && $this->sessions->forAnotherMember($b)) {
            throw new ActivityError('Prima conferma la prenotazione fatta per te: poi comparirà il biglietto.');
        }
        $last = ($s->end_date ?? $s->session_date)->format('Y-m-d');
        if ($last < now('Europe/Rome')->toDateString()) {
            throw new ActivityError('La data è passata.');
        }

        return [
            'activity' => $a->name, 'date' => $s->session_date->format('Y-m-d'), 'end_date' => $s->end_date?->format('Y-m-d'), 'start' => $s->start_time, 'end' => $s->end_time,
            'location' => $s->location ?? $a->location, 'code' => BookingTickets::code($b->id), 'svg' => BookingTickets::svg($b->id),
        ];
    }

    /**
     * Le prenotazioni future fatte da $bookerId per altri soci e non ancora confermate («Prenotazioni fatte per altri soci»).
     *
     * @return list<array{booking_id: string, activity: string, date: string, start: string|null, who: string, fee: int}>
     */
    public function bookedForOthers(string $bookerId): array
    {
        $today = now('Europe/Rome')->toDateString();
        $out = [];
        $rows = SessionBooking::query()->join('app.activity_sessions as s', 's.id', '=', 'app.session_bookings.session_id')
            ->join('app.activities as a', 'a.id', '=', 's.activity_id')
            ->where('app.session_bookings.booked_by', $bookerId)->where('app.session_bookings.person_id', '<>', $bookerId)
            ->where('app.session_bookings.status', 'booked')->whereNull('app.session_bookings.confirmed_at')->whereNull('s.cancelled_at')
            ->where('s.session_date', '>=', $today)->orderBy('s.session_date')->limit(100)
            ->get(['app.session_bookings.*', 's.session_date', 's.start_time', 'a.name as activity_name']);
        foreach ($rows as $b) {
            if (! $this->sessions->forAnotherMember($b)) {
                continue;
            }
            $date = $b->getAttribute('session_date');
            $start = $b->getAttribute('start_time');
            $name = $b->getAttribute('activity_name');
            $out[] = ['booking_id' => $b->id, 'activity' => is_string($name) ? $name : '', 'date' => is_string($date) ? substr($date, 0, 10) : '',
                'start' => is_string($start) && $start !== '' ? substr($start, 0, 5) : null, 'who' => $this->sessions->payerLabel($b), 'fee' => $b->fee_due_cents];
        }

        return $out;
    }

    private function started(ActivitySession $s): bool
    {
        $now = now('Europe/Rome');
        $day = $s->session_date->format('Y-m-d');

        return $day < $now->toDateString()
            || ($day === $now->toDateString() && (! is_string($s->start_time) || $s->start_time === '' || substr($s->start_time, 0, 5) <= $now->format('H:i')));
    }

    /** @param  list<string>  $lines */
    private function notifyPerson(string $personId, string $subject, array $lines): void
    {
        $p = $this->db->connection($this->context->require()->connection)->table('app.people')->where('id', $personId)->first(['first_name', 'email']);
        $email = self::field($p, 'email');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
        Notification::route('mail', $email)->notify(new GroupBookingNotification($subject, 'Ciao '.self::field($p, 'first_name').',', $lines, $area, $org));
    }

    private function name(string $personId): string
    {
        $p = $this->db->connection($this->context->require()->connection)->table('app.people')->where('id', $personId)->first(['first_name', 'last_name']);

        return trim(self::field($p, 'first_name').' '.self::field($p, 'last_name'));
    }

    public function joinWaitlist(string $sessionId, string $personId): void
    {
        $this->assertBookable($sessionId);
        $this->sessions->waitlistJoin($sessionId, $personId);
    }

    public function assertBookable(string $sessionId): void
    {
        $s = $this->sessions->session($sessionId);
        $a = $this->activities->find($s->activity_id);
        $today = now('Europe/Rome')->toDateString();
        $day = $s->session_date->format('Y-m-d');
        $last = $s->end_date?->format('Y-m-d') ?? $day;
        // Una data è passata quando è finita il suo ultimo giorno, non il primo.
        if (! $a->kind->usesSessions() || $a->archived_at !== null || $s->cancelled_at !== null || $last < $today
            || $day > now('Europe/Rome')->addDays(self::DAYS_AHEAD)->toDateString()) {
            throw new ActivityError('Questa data non si prenota dall\'area soci.');
        }
        // Una data di un giorno si prenota anche il giorno stesso; su più giorni solo fino al giorno prima dell'inizio.
        if ($s->end_date !== null && $day <= $today) {
            throw new ActivityError('Le prenotazioni online si chiudono il giorno prima: per questa data rivolgiti alla segreteria.');
        }
    }

    /** Una data (non annullata, di un evento attivo) si prenota dall'area soci: le stesse finestre di assertBookable. */
    public static function bookableOnline(string $day, ?string $endDate, string $today): bool
    {
        return ($endDate ?? $day) >= $today && $day <= now('Europe/Rome')->addDays(self::DAYS_AHEAD)->toDateString() && ($endDate === null || $day > $today);
    }

    /**
     * Il socio sposta la sua prenotazione su un'altra data o un altro turno dello stesso evento (dal plugin 1.4.2): entro i termini
     * per annullare (RulesCancelPolicy), solo verso date prenotabili dall'area soci con posto. Una prenotazione fatta da un altro
     * socio si conferma prima di spostarla.
     *
     * @return list<string> chi è entrato dalla lista d'attesa
     */
    public function move(string $bookingId, string $personId, string $toSessionId): array
    {
        $b = $this->sessions->booking($bookingId);
        if ($b->person_id !== $personId || $b->status !== 'booked') {
            throw new ActivityError('Prenotazione non trovata.');
        }
        if ($b->confirmed_at === null && $this->sessions->forAnotherMember($b)) {
            throw new ActivityError('Questa prenotazione l\'ha fatta un altro socio: confermala prima di cambiare data.');
        }
        $s = $this->sessions->session($b->session_id);
        $eval = $this->policy($b, $s, $this->activities->find($s->activity_id));
        if (! $eval['allowed']) {
            throw new ActivityError(CancelPolicy::message($eval));
        }
        if (! in_array($toSessionId, array_column($this->sessions->moveTargets($b->id, true), 'id'), true)) {
            throw new ActivityError('Per questa data le prenotazioni online sono chiuse o i posti sono finiti: rivolgiti alla segreteria.');
        }
        $this->assertBookable($toSessionId);

        return $this->sessions->moveBooking($b->id, $toSessionId, null, true);
    }

    /** Un campo di testo di una riga letta dal database (vuoto se la riga o il campo mancano). */
    private static function field(?object $row, string $key): string
    {
        $v = $row === null ? null : (get_object_vars($row)[$key] ?? null);

        return is_string($v) ? $v : '';
    }
}
