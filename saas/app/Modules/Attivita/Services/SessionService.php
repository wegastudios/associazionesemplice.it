<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityOccupancy;
use App\Modules\Attivita\Jobs\SendBookingMovedEmail;
use App\Modules\Attivita\Jobs\SendPromotionEmail;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Rules\Pricing;
use App\Modules\Attivita\Rules\SessionRules;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\DonationInvites;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Risorse\Contracts\ResourceBookings;
use App\Modules\Soci\Contracts\GroupPeople;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\People;
use App\Modules\Soci\Contracts\Suspensions;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Eventi con prenotazioni (dall'ActivityService e dal Waitlist del plugin): date con i loro posti, prenotazioni alla
 * singola data con il dovuto fissato (contributo, listino o ingresso di un pacchetto), lista d'attesa che si scorre da
 * sola quando si libera un posto, incassi in prima nota legati all'attività.
 *
 * @phpstan-type BookingRow array{id: string, person_id: string, name: string, type: string, active: bool, transferred: bool, fee: int, paid: int, state: string, list: string|null, package_left: int|null, from_package: bool}
 */
final readonly class SessionService
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ActivityService $activities,
        private Ledger $ledger,
        private AuditLog $audit,
        private ResourceBookings $resources,
        private ActivityOccupancy $occupancy,
        private ActivityVat $vat,
        private Entitlements $entitlements,
        private People $people,
        private MemberFeeOption $memberFees,
        private DonationInvites $invites,
        private GroupPeople $groupPeople,
    ) {}

    /**
     * Come si chiama chi partecipa nei documenti di chi paga per lui (dal plugin, participant_name): il nome se non è socio,
     * se è un minore di chi paga o se paga lui stesso; per un altro socio adulto «socio con tessera n. …».
     */
    public function participantLabel(SessionBooking $b): string
    {
        $p = $this->person($b->person_id);
        if ($p === null) {
            return 'altro partecipante';
        }
        if (! $this->forAnotherMember($b)) {
            return $p['name'];
        }
        $card = $this->groupPeople->cardOf($b->person_id);

        return $card === null ? $p['name'] : 'socio con tessera n. '.$card;
    }

    /**
     * Come si chiama chi partecipa nel riepilogo di chi paga (area soci, quote, email): per un altro socio adulto nome e
     * cognome e «socio con tessera n. …» (consulenti, 27/11/2026). Le ricevute restano con la sola tessera (participantLabel).
     */
    public function payerLabel(SessionBooking $b): string
    {
        $p = $this->person($b->person_id);
        if ($p === null || ! $this->forAnotherMember($b)) {
            return $this->participantLabel($b);
        }
        $card = $this->groupPeople->cardOf($b->person_id);

        return $p['name'].($card === null ? '' : ', socio con tessera n. '.$card);
    }

    /** Prenotata da un altro socio per un socio che non è un suo minore (dal plugin, booked_by_other_member senza la conferma). */
    public function forAnotherMember(SessionBooking $b): bool
    {
        if ($b->booked_by === null || $b->booked_by === $b->person_id) {
            return false;
        }
        $p = $this->person($b->person_id);
        if ($p === null || ! MemberType::from($p['type'])->isMember()) {
            return false;
        }
        foreach ($this->people->guardians($b->person_id) as $g) {
            if ($g['id'] === $b->booked_by) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rifiuta una data con orario che si sovrappone a una prenotazione della risorsa dell'attività o a una data di
     * un'altra attività sulla stessa risorsa. Senza risorsa o senza orario non c'è niente da controllare.
     */
    private function assertFree(Activity $activity, string $date, ?string $start, ?string $end, ?string $exceptSessionId = null, ?string $endDate = null): void
    {
        if ($activity->resource_id === null) {
            return;
        }
        // Senza orari la data occupa il giorno intero.
        [$from, $to] = SessionRules::slot($date, $start, $end, $endDate);
        $when = $endDate !== null ? 'fino al '.date('d/m/Y', (int) strtotime($endDate)) : ($start === null && $end === null ? 'tutto il giorno' : 'dalle '.($start ?? '00:00').' alle '.($end ?? '24:00'));
        $what = $this->resources->busy($activity->resource_id, $from, $to)[0]['label'] ?? null;
        $what = $what !== null ? 'già '.$what : null;
        if ($what === null) {
            $other = $this->occupancy->busy($activity->resource_id, $from, $to, $exceptSessionId)[0]['label'] ?? null;
            $what = $other !== null ? 'già l\'attività «'.$other.'»' : null;
        }
        if ($what !== null) {
            $name = $this->resources->names([$activity->resource_id])[$activity->resource_id] ?? 'La risorsa';
            throw new ActivityError($name.' è occupata il '.date('d/m/Y', (int) strtotime($date)).' '.$when.': c\'è '.$what.'.');
        }
    }

    /** Oltre una settimana serve la conferma di chi inserisce: un anno sbagliato fa durare una data mesi. */
    private function assertDuration(int $days, bool $confirmed): void
    {
        if ($days > SessionRules::LONG_DAYS && ! $confirmed) {
            throw new ActivityError('Questa data dura '.$days.' giorni: è giusto? Se sì, spunta «Confermo la durata» e salva di nuovo.');
        }
    }

    /** Due date della stessa attività non si sovrappongono quando una delle due dura più giorni. */
    private function assertNoOverlap(string $activityId, string $date, ?string $endDate, ?string $exceptSessionId = null): void
    {
        $q = ActivitySession::query()->where('activity_id', $activityId)->whereNull('cancelled_at');
        if ($exceptSessionId !== null) {
            $q->where('id', '!=', $exceptSessionId);
        }
        foreach ($q->get(['session_date', 'end_date']) as $o) {
            $oEnd = $o->end_date?->format('Y-m-d');
            if (($endDate !== null || $oEnd !== null) && SessionRules::overlap($date, $endDate, $o->session_date->format('Y-m-d'), $oEnd)) {
                throw new ActivityError('Due date della stessa attività non possono sovrapporsi.');
            }
        }
    }

    /**
     * Le date di un'attività con i posti presi e la lista d'attesa.
     *
     * @return list<array{id: string, date: string, end_date: string|null, start: string|null, end: string|null, location: string|null, capacity: int|null, taken: int, free: int|null, waiting: int, cancelled: bool, ongoing: bool}>
     */
    public function sessions(Activity $activity): array
    {
        $today = now()->toDateString();
        $rows = ActivitySession::query()->where('activity_id', $activity->id)->orderBy('session_date')->orderBy('start_time')->get();
        $ids = array_values($rows->map(static fn (ActivitySession $s): string => $s->id)->all());
        $taken = $this->countBy('app.session_bookings', 'session_id', $ids, 'booked');
        $waiting = $this->countBy('app.session_waitlist', 'session_id', $ids, 'waiting');

        return array_values($rows->map(static fn (ActivitySession $s): array => [
            'id' => $s->id, 'date' => $s->session_date->format('Y-m-d'), 'end_date' => $s->end_date?->format('Y-m-d'), 'start' => $s->start_time, 'end' => $s->end_time, 'location' => $s->location,
            'capacity' => $s->capacity, 'taken' => $taken[$s->id] ?? 0, 'free' => SessionRules::free($s->capacity, $taken[$s->id] ?? 0, $activity->slot_mode === 'single'),
            'waiting' => $waiting[$s->id] ?? 0, 'cancelled' => $s->cancelled_at !== null,
            'ongoing' => $s->end_date !== null && $s->session_date->format('Y-m-d') <= $today && $s->end_date->format('Y-m-d') >= $today,
        ])->all());
    }

    public function session(string $id): ActivitySession
    {
        $s = Str::isUuid($id) ? ActivitySession::query()->find($id) : null;

        return $s ?? throw new ActivityError('Data non trovata.');
    }

    /**
     * Aggiunge una data, o una ogni settimana fino a $to. Le date già presenti (stesso giorno e ora) non si duplicano.
     *
     * @return int date create
     */
    public function addDates(string $activityId, string $from, ?string $to, bool $weekly, ?string $start, ?string $end, ?string $location, ?int $capacity, ?string $endDate = null, bool $confirmLong = false): int
    {
        $activity = $this->bookable($activityId);
        $start = SessionRules::time($start);
        $end = SessionRules::time($end);
        $endDate = SessionRules::endDate($from, $endDate);
        $days = SessionRules::days($from, $endDate);
        $this->assertDuration($days, $confirmLong);
        if ($endDate === null && $start !== null && $end !== null && $end <= $start) {
            throw new ActivityError('L\'ora di fine deve essere dopo quella di inizio.');
        }
        if ($capacity !== null && $capacity < 1) {
            throw new ActivityError('I posti devono essere almeno 1 (lascia vuoto per non mettere limite).');
        }
        $year = $this->activities->year($activity);
        $dates = SessionRules::newDates($from, $to, $weekly);
        foreach ($dates as $i => $d) {
            $last = SessionRules::shifted($d, $days) ?? $d;
            if ($last > $year['end'] && $d >= $year['start']) {
                throw new ActivityError(ActivityService::beyondYear($last, $year));
            }
            if ($d < $year['start'] || $last > $year['end']) {
                throw new ActivityError('La data '.date('d/m/Y', (int) strtotime($d)).' è fuori dall\'anno delle attività '.$activity->social_year.'.');
            }
            if ($days > 1 && isset($dates[$i + 1]) && $dates[$i + 1] <= $last) {
                throw new ActivityError('Due date della stessa attività non possono sovrapporsi.');
            }
        }
        // Evento a turni (piano turni, PR 4): ogni data si divide in turni, ognuno una data con il suo orario.
        $items = $activity->slot_minutes > 0
            ? SessionRules::split($dates, $start, $end, $days > 1 ? $endDate : null, $activity->slot_minutes)
            : array_map(static fn (string $d): array => ['date' => $d, 'start' => $start, 'end' => $end], $dates);
        $have = [];
        foreach (ActivitySession::query()->where('activity_id', $activity->id)->get(['session_date', 'start_time']) as $s) {
            $have[$s->session_date->format('Y-m-d').'|'.($s->start_time ?? '')] = true;
        }
        $windows = [];
        foreach ($items as $it) {
            if (! isset($have[$it['date'].'|'.($it['start'] ?? '')])) {
                $this->assertNoOverlap($activity->id, $it['date'], SessionRules::shifted($it['date'], $days));
                $windows[] = SessionRules::slot($it['date'], $it['start'], $it['end'], SessionRules::shifted($it['date'], $days));
                if (! $activity->occupy_on_booking && $activity->resource_block === null) {
                    $this->assertFree($activity, $it['date'], $it['start'], $it['end'], null, SessionRules::shifted($it['date'], $days));
                }
            }
        }
        if ($windows !== []) {
            // Evento in un blocco di manifestazione: il periodo si allarga alle date nuove e va controllato per intero.
            $this->activities->assertBlockFits($activity, $windows);
        }
        $made = 0;
        $this->connection()->transaction(function () use ($items, $have, $activity, $days, $location, $capacity, &$made): void {
            foreach ($items as $it) {
                if (! isset($have[$it['date'].'|'.($it['start'] ?? '')])) {
                    (new ActivitySession(['activity_id' => $activity->id, 'session_date' => $it['date'], 'end_date' => SessionRules::shifted($it['date'], $days), 'start_time' => $it['start'], 'end_time' => $it['end'],
                        'location' => $location === null || trim($location) === '' ? null : mb_substr(trim($location), 0, 190), 'capacity' => $capacity]))->save();
                    $made++;
                }
            }
        });
        if ($made > 0) {
            $this->audit->record('session.added', 'app.activities', $activity->id, ['count' => $made, 'first' => $dates[0]]);
        }

        return $made;
    }

    /**
     * Cambia orario, luogo e posti di una data; con più posti entrano quelli in lista d'attesa.
     *
     * @return list<string> chi è entrato
     */
    public function updateSession(string $sessionId, ?string $start, ?string $end, ?string $location, ?int $capacity, ?string $endDate = null, bool $confirmLong = false): array
    {
        $s = $this->session($sessionId);
        $start = SessionRules::time($start);
        $end = SessionRules::time($end);
        $day = $s->session_date->format('Y-m-d');
        $endDate = SessionRules::endDate($day, $endDate);
        $this->assertDuration(SessionRules::days($day, $endDate), $confirmLong);
        if ($endDate === null && $start !== null && $end !== null && $end <= $start) {
            throw new ActivityError('L\'ora di fine deve essere dopo quella di inizio.');
        }
        $activity = $this->activities->find($s->activity_id);
        $this->assertNoOverlap($activity->id, $day, $endDate, $s->id);
        if (! $activity->occupy_on_booking && $activity->resource_block === null) {
            $this->assertFree($activity, $day, $start, $end, $s->id, $endDate);
        }
        // Evento in un blocco: la vecchia posizione di questa data non conta, il periodo si ricalcola con la nuova.
        $this->activities->assertBlockFits($activity, [SessionRules::slot($day, $start, $end, $endDate)], $s->id);
        $taken = $this->taken($s->id);
        if ($capacity !== null && $capacity < max(1, $taken)) {
            throw new ActivityError('Ci sono già '.$taken.' prenotati: i posti non possono essere meno.');
        }
        $s->fill(['end_date' => $endDate, 'start_time' => $start, 'end_time' => $end, 'location' => $location === null || trim($location) === '' ? null : mb_substr(trim($location), 0, 190), 'capacity' => $capacity]);
        $s->save();
        $this->audit->record('session.updated', 'app.activities', $s->activity_id, ['session' => $s->id]);

        return $this->promote($s->id);
    }

    /**
     * Cambio orario da un giorno in poi (piano turni, PR 3; come change_sessions_time del plugin 1.4.0): le date non annullate
     * dal giorno $from compreso, del giorno della settimana scelto (0 = tutti) e, se indicato, solo quelle che oggi iniziano
     * alle $onlyStart prendono il nuovo orario. Le prenotazioni seguono la data: si restituisce chi avvisare. Tutto o niente.
     *
     * @return array{changed: int, booked: list<array{date: string, start: string|null, names: list<string>}>}
     */
    public function changeTimes(string $activityId, string $from, int $weekday, ?string $onlyStart, ?string $start, ?string $end): array
    {
        $activity = $this->bookable($activityId);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || ! checkdate((int) substr($from, 5, 2), (int) substr($from, 8, 2), (int) substr($from, 0, 4))) {
            throw new ActivityError('Indica da quale giorno vale il nuovo orario.');
        }
        $year = $this->activities->year($activity);
        if ($from > $year['end']) {
            throw new ActivityError(ActivityService::beyondYear($from, $year));
        }
        $this->activities->assertFiscalYearOpen($from);
        $start = SessionRules::time($start) ?? throw new ActivityError('Indica l\'ora di inizio del nuovo orario.');
        $end = SessionRules::time($end);
        if ($activity->slot_minutes > 0) {
            return $this->changeSlotTimes($activity, $from, $weekday, $start, $end);
        }
        $onlyStart = SessionRules::time($onlyStart);
        $pick = [];
        $perDay = [];
        foreach (ActivitySession::query()->where('activity_id', $activity->id)->whereNull('cancelled_at')->where('session_date', '>=', $from)->orderBy('session_date')->get() as $s) {
            $d = $s->session_date->format('Y-m-d');
            if (($weekday >= 1 && $weekday <= 7 && (int) $s->session_date->format('N') !== $weekday) || ($onlyStart !== null && $s->start_time !== $onlyStart)) {
                continue;
            }
            $pick[] = $s;
            $perDay[$d] = ($perDay[$d] ?? 0) + 1;
        }
        if ($pick === []) {
            throw new ActivityError('Nessuna data da cambiare da quel giorno con le scelte fatte.');
        }
        foreach ($perDay as $d => $n) {
            if ($n > 1) {
                throw new ActivityError('Il '.date('d/m/Y', (int) strtotime($d)).' ci sono più date dell\'evento: scegli in «solo le date delle ore» quale orario cambiare.');
            }
        }
        $ids = array_map(static fn (ActivitySession $s): string => $s->id, $pick);
        foreach ($pick as $s) {
            $d = $s->session_date->format('Y-m-d');
            $endDate = $s->end_date?->format('Y-m-d');
            if ($endDate === null && $end !== null && $end <= $start) {
                throw new ActivityError('L\'ora di fine deve venire dopo quella di inizio.');
            }
            if (ActivitySession::query()->where('activity_id', $activity->id)->where('session_date', $d)->where('start_time', $start)->whereNotIn('id', $ids)->exists()) {
                throw new ActivityError('Il '.date('d/m/Y', (int) strtotime($d)).' c\'è già una data dell\'evento alle '.$start.'.');
            }
            if (! $activity->occupy_on_booking && $activity->resource_block === null) {
                $this->assertFree($activity, $d, $start, $end, $s->id, $endDate);
            }
            $this->activities->assertBlockFits($activity, [SessionRules::slot($d, $start, $end, $endDate)], $s->id);
        }
        $booked = [];
        $rows = SessionBooking::query()->whereIn('session_id', $ids)->where('status', 'booked')->get(['session_id', 'person_id']);
        $people = $this->people(array_values(array_unique(array_map(static fn (SessionBooking $b): string => $b->person_id, $rows->all()))));
        foreach ($pick as $s) {
            $names = [];
            foreach ($rows as $b) {
                if ($b->session_id === $s->id && isset($people[$b->person_id])) {
                    $names[] = $people[$b->person_id]['name'];
                }
            }
            if ($names !== []) {
                $booked[] = ['date' => $s->session_date->format('Y-m-d'), 'start' => $s->start_time, 'names' => $names];
            }
        }
        $this->connection()->transaction(function () use ($activity, $pick, $start, $end, $from, $weekday): void {
            foreach ($pick as $s) {
                $s->fill(['start_time' => $start, 'end_time' => $end])->save();
            }
            $this->audit->record('session.time_changed', 'app.activities', $activity->id, ['from' => $from, 'weekday' => $weekday, 'start' => $start, 'end' => $end, 'count' => count($pick)]);
        });

        return ['changed' => count($pick), 'booked' => $booked];
    }

    /**
     * Cambio orario di un evento a turni (come change_slot_times del plugin): per ogni giorno restano i turni che cadono
     * nel nuovo orario, gli altri si tolgono (bloccato se prenotati, con i nomi) e si aggiungono quelli che mancano.
     *
     * @return array{changed: int, booked: list<array{date: string, start: string|null, names: list<string>}>}
     */
    private function changeSlotTimes(Activity $activity, string $from, int $weekday, string $start, ?string $end): array
    {
        if ($end === null) {
            throw new ActivityError('Per un evento a turni indica anche l\'ora di fine del nuovo orario.');
        }
        $days = [];
        foreach (ActivitySession::query()->where('activity_id', $activity->id)->whereNull('end_date')->where('session_date', '>=', $from)->orderBy('session_date')->orderBy('start_time')->get() as $s) {
            if ($weekday >= 1 && $weekday <= 7 && (int) $s->session_date->format('N') !== $weekday) {
                continue;
            }
            $days[$s->session_date->format('Y-m-d')][] = $s;
        }
        $live = array_filter($days, static fn (array $list): bool => array_filter($list, static fn (ActivitySession $s): bool => $s->cancelled_at === null) !== []);
        if ($live === []) {
            throw new ActivityError('Nessuna data da cambiare da quel giorno con le scelte fatte.');
        }
        $drop = [];
        $add = [];
        $revive = [];
        $whole = []; // date intere, non divise in turni (create prima di accendere i turni): cambia solo l'orario
        foreach ($live as $d => $list) {
            $open = array_values(array_filter($list, static fn (ActivitySession $s): bool => $s->cancelled_at === null));
            if (count($open) === 1 && ! self::isSlot($open[0], $activity->slot_minutes)) {
                $whole[] = $open[0];

                continue;
            }
            $wanted = [];
            foreach (SessionRules::split([$d], $start, $end, null, $activity->slot_minutes) as $slot) {
                $wanted[(string) $slot['start']] = $slot;
            }
            $first = null;
            foreach ($list as $s) {
                $first ??= $s->cancelled_at === null ? $s : null;
                if (isset($wanted[(string) $s->start_time])) {
                    if ($s->cancelled_at !== null) {
                        $revive[] = [$s, $wanted[(string) $s->start_time]];
                    }
                    unset($wanted[(string) $s->start_time]);
                } elseif ($s->cancelled_at === null) {
                    $drop[] = $s;
                }
            }
            foreach ($wanted as $slot) {
                $add[] = ['slot' => $slot, 'like' => $first];
            }
        }
        $dropIds = array_map(static fn (ActivitySession $s): string => $s->id, $drop);
        $rows = SessionBooking::query()->whereIn('session_id', $dropIds)->where('status', 'booked')->get(['session_id', 'person_id']);
        if ($rows->isNotEmpty()) {
            $people = $this->people(array_values(array_unique(array_map(static fn (SessionBooking $b): string => $b->person_id, $rows->all()))));
            $msg = [];
            foreach ($drop as $s) {
                $names = [];
                foreach ($rows as $b) {
                    if ($b->session_id === $s->id) {
                        $names[] = $people[$b->person_id]['name'] ?? '?';
                    }
                }
                if ($names !== []) {
                    $msg[] = date('d/m/Y', (int) strtotime($s->session_date->format('Y-m-d'))).' alle '.$s->start_time.' ('.implode(', ', $names).')';
                }
            }
            throw new ActivityError('Con il nuovo orario sparirebbero turni già prenotati: '.implode('; ', $msg).'. Sposta o annulla prima queste prenotazioni.');
        }
        $windows = [];
        foreach ([...array_map(static fn (array $a): array => $a['slot'], $add), ...array_map(static fn (array $r): array => $r[1], $revive)] as $slot) {
            if (! $activity->occupy_on_booking && $activity->resource_block === null) {
                $this->assertFree($activity, $slot['date'], $slot['start'], $slot['end'], null, null);
            }
            $windows[] = SessionRules::slot($slot['date'], $slot['start'], $slot['end'], null);
        }
        if ($windows !== []) {
            $this->activities->assertBlockFits($activity, $windows);
        }
        // Date intere: come negli eventi senza turni, la data resta con le sue prenotazioni e i prenotati si elencano da avvisare.
        $booked = [];
        if ($whole !== []) {
            if ($end <= $start) {
                throw new ActivityError('L\'ora di fine deve venire dopo quella di inizio.');
            }
            $wholeIds = array_map(static fn (ActivitySession $s): string => $s->id, $whole);
            foreach ($whole as $s) {
                $d = $s->session_date->format('Y-m-d');
                if (ActivitySession::query()->where('activity_id', $activity->id)->whereNull('cancelled_at')->where('session_date', $d)->where('start_time', $start)->whereNotIn('id', $wholeIds)->exists()) {
                    throw new ActivityError('Il '.date('d/m/Y', (int) strtotime($d)).' c\'è già una data dell\'evento alle '.$start.'.');
                }
                if (! $activity->occupy_on_booking && $activity->resource_block === null) {
                    $this->assertFree($activity, $d, $start, $end, $s->id, null);
                }
                $this->activities->assertBlockFits($activity, [SessionRules::slot($d, $start, $end, null)], $s->id);
            }
            $rows = SessionBooking::query()->whereIn('session_id', $wholeIds)->where('status', 'booked')->get(['session_id', 'person_id']);
            $people = $this->people(array_values(array_unique(array_map(static fn (SessionBooking $b): string => $b->person_id, $rows->all()))));
            foreach ($whole as $s) {
                $names = [];
                foreach ($rows as $b) {
                    if ($b->session_id === $s->id && isset($people[$b->person_id])) {
                        $names[] = $people[$b->person_id]['name'];
                    }
                }
                if ($names !== []) {
                    $booked[] = ['date' => $s->session_date->format('Y-m-d'), 'start' => $s->start_time, 'names' => $names];
                }
            }
        }
        $this->connection()->transaction(function () use ($activity, $drop, $add, $revive, $whole, $from, $weekday, $start, $end): void {
            foreach ($whole as $s) {
                $s->fill(['start_time' => $start, 'end_time' => $end])->save(); // la data resta, con le sue prenotazioni
            }
            foreach ($drop as $s) {
                $s->forceFill(['cancelled_at' => now()])->save(); // annullato, non cancellato: se torna nell'orario si riattiva
            }
            foreach ($revive as [$s, $slot]) {
                $s->forceFill(['cancelled_at' => null, 'end_time' => $slot['end']])->save();
            }
            foreach ($add as $a) {
                (new ActivitySession(['activity_id' => $activity->id, 'session_date' => $a['slot']['date'], 'start_time' => $a['slot']['start'], 'end_time' => $a['slot']['end'],
                    'location' => $a['like']?->location, 'capacity' => $a['like']?->capacity]))->save();
            }
            $this->audit->record('session.time_changed', 'app.activities', $activity->id, ['from' => $from, 'weekday' => $weekday, 'start' => $start, 'end' => $end,
                'count' => count($drop) + count($add) + count($revive) + count($whole), 'slots' => true]);
        });

        return ['changed' => count($drop) + count($add) + count($revive) + count($whole), 'booked' => $booked];
    }

    /** Una data è un turno se dura quanto un turno, nello stesso giorno (le date intere create prima dei turni non lo sono; is_slot del plugin). */
    private static function isSlot(ActivitySession $s, int $minutes): bool
    {
        if ($s->end_date !== null || $s->start_time === null || $s->end_time === null) {
            return false;
        }
        $m = static fn (string $t): int => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);

        return $m($s->end_time) - $m($s->start_time) === $minutes;
    }

    /** Annulla la data (con $future anche le successive). Le prenotazioni restano ma non contano; i rimborsi a parte. */
    /**
     * «Dividi in turni le date future» (decisione del titolare, 7/12/2026: vale nel plugin e qui). Accendere i turni su un evento
     * con date già fatte non le divide da sole: con questo pulsante le date future intere (da domani, di un giorno, con orario,
     * da sole nel loro giorno) si dividono in turni da slot_minutes. La data resta il primo turno (stesso id, niente cancellazioni);
     * gli altri turni si aggiungono con gli stessi posti e luogo. Le date con prenotazioni attive restano com'erano.
     *
     * @return array{split: int, kept: int} date divise e date lasciate intere perché prenotate
     */
    public function splitFutureIntoSlots(string $activityId): array
    {
        $activity = $this->bookable($activityId);
        if ($activity->slot_minutes <= 0) {
            throw new ActivityError('Prima scegli la durata dei turni nella scheda dell\'evento.');
        }
        $minutes = $activity->slot_minutes;
        $tomorrow = now('Europe/Rome')->addDay()->toDateString();
        $live = ActivitySession::query()->where('activity_id', $activity->id)->whereNull('cancelled_at')->where('session_date', '>=', $tomorrow)->get();
        $perDay = [];
        foreach ($live as $s) {
            $perDay[$s->session_date->format('Y-m-d')][] = $s;
        }
        $booked = [];
        foreach ($this->connection()->table('app.session_bookings')->whereIn('session_id', $live->pluck('id')->all())->where('status', 'booked')->distinct()->pluck('session_id') as $id) {
            if (is_string($id)) {
                $booked[$id] = true;
            }
        }
        $plan = [];
        $kept = 0;
        foreach ($perDay as $day => $list) {
            $s = $list[0];
            if (count($list) !== 1 || $s->end_date !== null || ! is_string($s->start_time) || ! is_string($s->end_time)) {
                continue;
            }
            $span = self::clock($s->end_time) - self::clock($s->start_time);
            if ($span < 2 * $minutes) {
                continue; // già un turno (o più corta di due turni): non c'è niente da dividere
            }
            if (isset($booked[$s->id])) {
                $kept++;

                continue;
            }
            $plan[] = [$s, SessionRules::split([$day], $s->start_time, $s->end_time, null, $minutes)];
        }
        $this->connection()->transaction(function () use ($plan, $activity): void {
            foreach ($plan as [$s, $slots]) {
                $first = array_shift($slots);
                if ($first === null) {
                    continue;
                }
                $s->start_time = $first['start'];
                $s->end_time = $first['end'];
                $s->save();
                foreach ($slots as $it) {
                    (new ActivitySession(['activity_id' => $activity->id, 'session_date' => $it['date'], 'start_time' => $it['start'], 'end_time' => $it['end'],
                        'location' => $s->location, 'capacity' => $s->capacity]))->save();
                }
            }
        });
        if ($plan !== []) {
            $this->audit->record('session.split', 'app.activities', $activity->id, ['count' => count($plan), 'kept' => $kept, 'minutes' => $minutes]);
        }

        return ['split' => count($plan), 'kept' => $kept];
    }

    public function cancelSession(string $sessionId, bool $future = false): int
    {
        $s = $this->session($sessionId);
        $q = ActivitySession::query()->where('activity_id', $s->activity_id)->whereNull('cancelled_at');
        $future ? $q->where('session_date', '>=', $s->session_date->format('Y-m-d')) : $q->where('id', $s->id);
        $n = $q->update(['cancelled_at' => now(), 'updated_at' => now()]);
        $this->audit->record('session.cancelled', 'app.activities', $s->activity_id, ['session' => $s->id, 'count' => $n]);

        return $n;
    }

    /**
     * Prenota una persona a una data. Con $priceList il dovuto è quello del listino (un pacchetto copre più ingressi);
     * con $usePackage si usa un ingresso di un pacchetto già preso; altrimenti il contributo dei soci o degli ospiti.
     */
    /**
     * Prenota la persona. Con $bookedBy (un socio che prenota per un'altra persona) il contributo è a suo carico.
     */
    public function book(string $sessionId, string $personId, ?string $priceList = null, bool $usePackage = false, ?string $userId = null, ?string $bookedBy = null): SessionBooking
    {
        $bookedBy = $bookedBy === $personId ? null : $bookedBy;
        if (app(Suspensions::class)->isSuspended($personId)) {
            throw new ActivityError('Il socio è sospeso: va riattivato dalla sua scheda prima di prenotarlo.');
        }

        return $this->connection()->transaction(function () use ($sessionId, $personId, $priceList, $usePackage, $userId, $bookedBy): SessionBooking {
            // La data bloccata finché la transazione non finisce: due prenotazioni insieme non superano i posti.
            $this->connection()->table('app.activity_sessions')->where('id', $sessionId)->lockForUpdate()->first(['id']);
            $s = $this->session($sessionId);
            if ($s->cancelled_at !== null) {
                throw new ActivityError('Questa data è annullata.');
            }
            $activity = $this->activities->find($s->activity_id);
            if ($activity->archived_at !== null) {
                throw new ActivityError('L\'attività è archiviata.');
            }
            if ($activity->occupy_on_booking) {
                // La data occupa la risorsa solo da quando ha prenotazioni: se la fascia è già occupata altrove si rifiuta.
                $this->assertFree($activity, $s->session_date->format('Y-m-d'), $s->start_time, $s->end_time, $s->id, $s->end_date?->format('Y-m-d'));
            }
            $person = $this->person($personId) ?? throw new ActivityError('Persona non trovata.');
            if ($person['type'] === MemberType::Guardian->value) {
                throw new ActivityError('Un genitore o tutore non socio non partecipa alle attività: prenota il minore.');
            }
            $existing = SessionBooking::query()->where('session_id', $s->id)->where('person_id', $personId)->first();
            if ($existing?->status === 'booked') {
                throw new ActivityError($person['name'].' ha già una prenotazione per questa data.');
            }
            if ($activity->slot_mode === 'single' && $this->slotTakenByOthers($s->id, $bookedBy ?? $personId)) {
                // Turni «uno alla volta»: il turno è di chi l'ha prenotato (con le persone che ha prenotato insieme).
                throw new ActivityError('Questo turno è già prenotato: scegli un altro orario.');
            }
            $free = SessionRules::free($s->capacity, $this->taken($s->id));
            if ($free === 0) {
                throw new ActivityError('Posti esauriti per questa data ('.$s->capacity.'): puoi mettere la persona in lista d\'attesa.');
            }
            if ($existing !== null && $bookedBy !== null && $existing->declined_at !== null) {
                // Si era tolta da una prenotazione fatta da altri: per questa data nessun altro socio può più prenotarla.
                throw new ActivityError($person['name'].': per questa data non può essere prenotata da altri.');
            }
            if ($existing !== null && ($this->settled([$existing->id])[$existing->id] ?? 0) > 0 && $existing->debtor() !== ($bookedBy ?? $personId)) {
                throw new ActivityError($person['name'].': Per questa data c\'è una prenotazione precedente da sistemare: scrivi alla segreteria.');
            }
            $price = $this->price($activity, $person, $priceList, $usePackage);
            $booking = $existing ?? new SessionBooking(['session_id' => $s->id, 'person_id' => $personId]);
            $booking->fill($price + ['status' => 'booked', 'created_by' => $userId, 'booked_by' => $bookedBy]);
            $booking->cancelled_at = null;
            $booking->declined_at = null;
            $booking->confirmed_at = null;
            $booking->transferred_to = null;
            $booking->save();
            $this->connection()->table('app.session_waitlist')->where('session_id', $s->id)->where('person_id', $personId)->where('status', 'waiting')
                ->update(['status' => 'promoted', 'resolved_at' => now()]);
            $this->audit->record('booking.created', 'app.activities', $activity->id, ['session' => $s->id, 'person_id' => $personId, 'fee' => $booking->fee_due_cents, 'package' => $booking->package_of !== null, 'booked_by' => $bookedBy]);

            return $booking;
        });
    }

    /**
     * Annulla la prenotazione (gli incassi restano: il rimborso si registra a parte).
     *
     * @return list<string> chi è entrato dalla lista d'attesa
     */
    public function cancelBooking(string $bookingId): array
    {
        $b = $this->booking($bookingId);
        if ($b->status !== 'booked') {
            throw new ActivityError('La prenotazione è già annullata.');
        }
        if ($b->package_entries > 1 && SessionBooking::query()->where('package_of', $b->id)->where('status', 'booked')->exists()) {
            throw new ActivityError('Con questo pacchetto ci sono altre prenotazioni: annulla prima quelle.');
        }
        $b->status = 'cancelled';
        $b->cancelled_at = now()->toImmutable();
        $b->save();
        $s = $this->session($b->session_id);
        $this->audit->record('booking.cancelled', 'app.activities', $s->activity_id, ['session' => $s->id, 'person_id' => $b->person_id]);

        return $this->promote($s->id);
    }

    /**
     * Date dello stesso evento su cui spostare una prenotazione (dal plugin 1.4.2, move_targets): future, non annullate, diverse da
     * quella di partenza e senza un'altra riga della persona (anche annullata: la data ha già la sua prenotazione). Con $member solo
     * quelle prenotabili dall'area soci, con posto e, nei turni «uno alla volta», libere.
     *
     * @return list<array{id: string, date: string, end_date: string|null, start: string|null}>
     */
    public function moveTargets(string $bookingId, bool $member = false): array
    {
        $b = $this->booking($bookingId);
        $s = $this->session($b->session_id);
        $activity = $this->activities->find($s->activity_id);
        $today = now('Europe/Rome')->toDateString();
        $mine = $this->connection()->table('app.session_bookings')->where('person_id', $b->person_id)->pluck('session_id')->all();
        $year = $member && ($this->settled([$b->id])[$b->id] ?? 0) > 0 ? $this->ledger->fiscalYearOf($s->session_date->format('Y-m-d')) : null;
        $out = [];
        foreach ($this->sessions($activity) as $t) {
            if ($t['id'] === $s->id || $t['cancelled'] || $t['date'] < $today || in_array($t['id'], $mine, true)) {
                continue;
            }
            if ($year !== null && $this->ledger->fiscalYearOf($t['date']) !== $year) {
                continue; // già pagata: al socio solo le date dello stesso anno fiscale
            }
            if ($member && ($t['free'] === 0 || ! MemberActivitiesService::bookableOnline($t['date'], $t['end_date'], $today))) {
                continue;
            }
            $out[] = ['id' => $t['id'], 'date' => $t['date'], 'end_date' => $t['end_date'], 'start' => $t['start']];
        }

        return $out;
    }

    /**
     * Sposta una prenotazione attiva su un'altra data o un altro turno dello stesso evento (dal plugin 1.4.2, move_booking: la
     * segreteria e il socio). È la stessa prenotazione: contributo, listino, pacchetto, chi l'ha fatta e gli incassi (legati alla
     * prenotazione) seguono la data; nessun movimento di prima nota cambia, quindi una prenotazione pagata si sposta solo nello stesso
     * anno fiscale (sameCompetence). Il posto lasciato passa alla lista d'attesa e la persona
     * (o chi ne fa le veci) riceve un'email con la data nuova.
     *
     * @return list<string> chi è entrato dalla lista d'attesa nella data lasciata
     */
    public function moveBooking(string $bookingId, string $toSessionId, ?string $userId = null, bool $member = false): array
    {
        $b = $this->booking($bookingId);
        $from = $this->session($b->session_id);
        $to = $this->session($toSessionId);
        if ($from->id === $to->id || $from->activity_id !== $to->activity_id) {
            throw new ActivityError('Scegli un\'altra data dello stesso evento.');
        }
        if ($to->cancelled_at !== null || $to->session_date->format('Y-m-d') < now('Europe/Rome')->toDateString()) {
            throw new ActivityError('Questa data non è più disponibile.');
        }
        if ($b->status !== 'booked') {
            throw new ActivityError('La prenotazione da spostare non è attiva.');
        }
        // L'equivalente dell'ingresso registrato del plugin: la presenza segnata nella data di partenza.
        if ($this->connection()->table('app.attendance')->where('activity_id', $from->activity_id)->where('lesson_date', $from->session_date->format('Y-m-d'))
            ->where('person_id', $b->person_id)->where('present', true)->exists()) {
            throw new ActivityError('La presenza è già registrata: la prenotazione non si sposta.');
        }
        if (($this->settled([$b->id])[$b->id] ?? 0) > 0 && ! $this->sameCompetence($from, $to)) {
            throw new ActivityError($this->otherYearMessage($from));
        }

        $this->connection()->transaction(function () use ($b, $from, $to, $userId, $member): void {
            // Le due date bloccate (in ordine fisso, niente stalli) finché la transazione non finisce: i posti non si superano.
            $this->connection()->table('app.activity_sessions')->whereIn('id', [$from->id, $to->id])->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = SessionBooking::query()->whereKey($b->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'booked' || $locked->session_id !== $from->id) {
                throw new ActivityError('La prenotazione da spostare non è attiva.');
            }
            $activity = $this->activities->find($to->activity_id);
            if ($activity->archived_at !== null) {
                throw new ActivityError('L\'attività è archiviata.');
            }
            if (SessionBooking::query()->where('session_id', $to->id)->where('person_id', $locked->person_id)->exists()) {
                throw new ActivityError('Questa persona ha già una prenotazione (anche annullata) per quella data: prenotala da lì.');
            }
            if ($activity->slot_mode === 'single' && $this->slotTakenByOthers($to->id, $locked->debtor())) {
                throw new ActivityError('Questo turno è già prenotato: scegli un altro orario.');
            }
            if (SessionRules::free($to->capacity, $this->taken($to->id)) === 0) {
                throw new ActivityError('Posti esauriti per questa data ('.$to->capacity.').');
            }
            if ($activity->occupy_on_booking) {
                $this->assertFree($activity, $to->session_date->format('Y-m-d'), $to->start_time, $to->end_time, $to->id, $to->end_date?->format('Y-m-d'));
            }
            $locked->session_id = $to->id;
            $locked->save();
            $this->connection()->table('app.session_waitlist')->where('session_id', $to->id)->where('person_id', $locked->person_id)->where('status', 'waiting')
                ->update(['status' => 'promoted', 'resolved_at' => now()]);
            $this->audit->record('booking.moved', 'app.activities', $activity->id, ['from' => $from->id, 'to' => $to->id, 'person_id' => $locked->person_id, 'member' => $member, 'by' => $userId]);
        });
        try {
            SendBookingMovedEmail::dispatch($this->context->require()->id, $b->id, $from->id);
        } catch (Throwable $e) {
            report($e); // un errore della posta non tocca lo spostamento
        }

        return $this->promote($from->id);
    }

    /**
     * Manda la conferma dello spostamento (dal lavoro in coda) alla persona o a chi ne fa le veci. Se nel frattempo la
     * prenotazione è stata annullata o spostata ancora, non manda niente.
     */
    public function sendMoved(string $bookingId, string $fromSessionId): void
    {
        $b = SessionBooking::query()->find($bookingId);
        $from = ActivitySession::query()->find($fromSessionId);
        if ($b === null || $from === null || $b->status !== 'booked' || $b->session_id === $from->id) {
            return;
        }
        $to = $this->session($b->session_id);
        $rcp = app(ActivityReminders::class)->recipient($b->person_id);
        if ($rcp === null) {
            return;
        }
        $activity = $this->activities->find($to->activity_id);
        $when = static fn (ActivitySession $x): string => $x->session_date->format('d/m/Y').(is_string($x->start_time) && $x->start_time !== '' ? ' alle '.substr($x->start_time, 0, 5) : '');
        $who = $rcp['about'] !== '' ? ' di '.$rcp['about'] : '';
        ['name' => $org, 'area' => $area] = $this->orgForMail();
        Notification::route('mail', $rcp['email'])->notifyNow(new GroupBookingNotification(
            'Prenotazione spostata: '.$activity->name,
            'Ciao '.$rcp['first_name'].',',
            [
                'la prenotazione'.$who.' per «'.$activity->name.'» è stata spostata dal '.$when($from).' al '.$when($to).'.',
                'Il contributo e i pagamenti già fatti restano validi.',
            ],
            $area,
            $org,
        ));
    }

    public function booking(string $id): SessionBooking
    {
        $b = Str::isUuid($id) ? SessionBooking::query()->find($id) : null;

        return $b ?? throw new ActivityError('Prenotazione non trovata.');
    }

    /**
     * Prenotati a una data, attivi per primi, con il pagato.
     *
     * @return list<BookingRow>
     */
    public function bookings(string $sessionId): array
    {
        $s = $this->session($sessionId);
        $activity = $this->activities->find($s->activity_id);
        $rows = SessionBooking::query()->where('session_id', $s->id)->get();
        $people = $this->people(array_values(array_unique($rows->map(static fn (SessionBooking $b): string => $b->person_id)->all())));
        $paid = $this->settled(array_values($rows->map(static fn (SessionBooking $b): string => $b->id)->all()));
        $used = $this->packageUsed(array_values($rows->filter(static fn (SessionBooking $b): bool => $b->package_entries > 1)->map(static fn (SessionBooking $b): string => $b->id)->all()));
        $out = [];
        foreach ($rows as $b) {
            $p = $people[$b->person_id] ?? null;
            if ($p === null) {
                continue;
            }
            $list = $b->price_list === null ? null : SessionRules::findList($activity->price_lists, $b->price_list);
            $out[] = [
                'id' => $b->id, 'person_id' => $b->person_id, 'name' => $p['name'], 'type' => MemberType::from($p['type'])->label(), 'active' => $b->status === 'booked', 'transferred' => $b->transferred_to !== null,
                'fee' => $b->fee_due_cents, 'paid' => $paid[$b->id] ?? 0, 'state' => Pricing::state($b->fee_due_cents, $paid[$b->id] ?? 0),
                'list' => $list['label'] ?? null, 'package_left' => $b->package_entries > 1 ? $b->package_entries - ($used[$b->id] ?? 1) : null,
                'from_package' => $b->package_of !== null,
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['active'] ? 0 : 1, mb_strtolower($a['name'])] <=> [$b['active'] ? 0 : 1, mb_strtolower($b['name'])]);

        return $out;
    }

    /**
     * Pacchetti di una persona per l'attività con ingressi ancora liberi, il più vecchio per primo.
     *
     * @return list<array{id: string, label: string, left: int}>
     */
    public function openPackages(string $personId, string $activityId): array
    {
        $activity = $this->activities->find($activityId);
        $rows = SessionBooking::query()->join('app.activity_sessions as s', 's.id', '=', 'app.session_bookings.session_id')
            ->where('app.session_bookings.person_id', $personId)->where('s.activity_id', $activity->id)->where('app.session_bookings.status', 'booked')
            ->where('app.session_bookings.package_entries', '>', 1)->orderBy('app.session_bookings.created_at')->get(['app.session_bookings.*']);
        $used = $this->packageUsed(array_values($rows->map(static fn (SessionBooking $b): string => $b->id)->all()));
        $out = [];
        foreach ($rows as $b) {
            $left = $b->package_entries - ($used[$b->id] ?? 1);
            if ($left > 0) {
                $out[] = ['id' => $b->id, 'label' => SessionRules::findList($activity->price_lists, (string) $b->price_list)['label'] ?? 'Pacchetto', 'left' => $left];
            }
        }

        return $out;
    }

    /**
     * Panoramica per la segreteria: i pacchetti dell'attività già pagati che hanno ancora ingressi, il più vecchio per primo.
     *
     * @return list<array{id: string, person_id: string, name: string, label: string, left: int, entries: int}>
     */
    public function paidPackages(string $activityId): array
    {
        $activity = $this->activities->find($activityId);
        $rows = SessionBooking::query()->join('app.activity_sessions as s', 's.id', '=', 'app.session_bookings.session_id')
            ->where('s.activity_id', $activity->id)->where('app.session_bookings.status', 'booked')
            ->where('app.session_bookings.package_entries', '>', 1)->orderBy('app.session_bookings.created_at')->get(['app.session_bookings.*']);
        $ids = array_values($rows->map(static fn (SessionBooking $b): string => $b->id)->all());
        $used = $this->packageUsed($ids);
        $paid = $this->settled($ids);
        $people = $this->people(array_values(array_unique($rows->map(static fn (SessionBooking $b): string => $b->person_id)->all())));
        $out = [];
        foreach ($rows as $b) {
            $left = $b->package_entries - ($used[$b->id] ?? 1);
            $state = Pricing::state($b->fee_due_cents, $paid[$b->id] ?? 0);
            if ($left <= 0 || ! in_array($state, [Pricing::PAID, Pricing::FREE], true) || ! isset($people[$b->person_id])) {
                continue;
            }
            $out[] = [
                'id' => $b->id, 'person_id' => $b->person_id, 'name' => $people[$b->person_id]['name'],
                'label' => SessionRules::findList($activity->price_lists, (string) $b->price_list)['label'] ?? 'Pacchetto',
                'left' => $left, 'entries' => $b->package_entries,
            ];
        }

        return $out;
    }

    /** In lista d'attesa per una data piena. */
    public function waitlistJoin(string $sessionId, string $personId): void
    {
        $s = $this->session($sessionId);
        if ($s->cancelled_at !== null) {
            throw new ActivityError('Questa data è annullata.');
        }
        if ($this->activities->find($s->activity_id)->slot_mode === 'single') {
            throw new ActivityError('Per i turni uno alla volta non c\'è lista d\'attesa: scegli un altro orario.');
        }
        if (SessionRules::free($s->capacity, $this->taken($s->id)) !== 0) {
            throw new ActivityError('Ci sono ancora posti liberi: puoi prenotare direttamente.');
        }
        $this->person($personId) ?? throw new ActivityError('Persona non trovata.');
        if (SessionBooking::query()->where('session_id', $s->id)->where('person_id', $personId)->where('status', 'booked')->exists()) {
            throw new ActivityError('Questa persona ha già una prenotazione per questa data.');
        }
        $c = $this->connection();
        if ($c->table('app.session_waitlist')->where('session_id', $s->id)->where('person_id', $personId)->where('status', 'waiting')->exists()) {
            throw new ActivityError('Questa persona è già in lista d\'attesa.');
        }
        $c->table('app.session_waitlist')->insert(['org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(), 'session_id' => $s->id, 'person_id' => $personId]);
        $this->audit->record('waitlist.joined', 'app.activities', $s->activity_id, ['session' => $s->id, 'person_id' => $personId]);
    }

    public function waitlistLeave(string $sessionId, string $personId): void
    {
        $s = $this->session($sessionId);
        $n = $this->connection()->table('app.session_waitlist')->where('session_id', $s->id)->where('person_id', $personId)->where('status', 'waiting')
            ->update(['status' => 'left', 'resolved_at' => now()]);
        if ($n === 0) {
            throw new ActivityError('Questa persona non è in lista d\'attesa.');
        }
        $this->audit->record('waitlist.left', 'app.activities', $s->activity_id, ['session' => $s->id, 'person_id' => $personId]);
    }

    /** @return list<array{person_id: string, name: string, since: string}> nell'ordine di arrivo */
    public function waitlist(string $sessionId): array
    {
        $out = [];
        foreach ($this->connection()->table('app.session_waitlist as w')->join('app.people as p', 'p.id', '=', 'w.person_id')
            ->where('w.session_id', $sessionId)->where('w.status', 'waiting')->orderBy('w.created_at')->orderBy('w.id')
            ->get(['w.person_id', 'p.first_name', 'p.last_name', 'w.created_at']) as $w) {
            if (is_string($w->person_id ?? null)) {
                $out[] = ['person_id' => $w->person_id, 'name' => self::name($w->last_name ?? null, $w->first_name ?? null),
                    'since' => is_string($w->created_at ?? null) ? date('d/m/Y', (int) strtotime($w->created_at)) : ''];
            }
        }

        return $out;
    }

    /**
     * Finché ci sono posti prenota il primo in lista (al contributo normale). Le date passate o annullate non si toccano.
     *
     * @return list<string> chi è entrato
     */
    public function promote(string $sessionId): array
    {
        $s = $this->session($sessionId);
        if ($s->cancelled_at !== null || ($s->end_date ?? $s->session_date)->format('Y-m-d') < now()->toDateString()) {
            return [];
        }
        $in = [];
        foreach ($this->waitlist($s->id) as $w) {
            if (SessionRules::free($s->capacity, $this->taken($s->id)) === 0) {
                break;
            }
            try {
                $booking = $this->book($s->id, $w['person_id']);
                $in[] = $w['name'];
                $mail = $this->notifyPromoted($s, $w['person_id'], $booking->fee_due_cents > 0);
                $this->audit->record('waitlist.promoted', 'app.activities', $s->activity_id, ['session' => $s->id, 'person_id' => $w['person_id'], 'mail' => $mail]);
            } catch (ActivityError) {
                $this->connection()->table('app.session_waitlist')->where('session_id', $s->id)->where('person_id', $w['person_id'])->where('status', 'waiting')
                    ->update(['status' => 'left', 'resolved_at' => now()]);
            }
        }

        return $in;
    }

    /**
     * Accoda l'avviso per email a chi è passato dalla lista d'attesa alla prenotazione. Nel lavoro ci sono solo
     * identificativi: indirizzo e testo si ricavano al momento dell'invio. Un errore non tocca l'iscrizione.
     *
     * @return 'queued'|'failed'
     */
    private function notifyPromoted(ActivitySession $s, string $personId, bool $toPay): string
    {
        try {
            SendPromotionEmail::dispatch($this->context->require()->id, $s->id, $personId, $toPay);
        } catch (Throwable $e) {
            report($e);

            return 'failed';
        }

        return 'queued';
    }

    /**
     * Manda l'avviso di promozione (dal lavoro in coda): il genitore o tutore operativo per un minore. Senza email
     * non fa niente; un errore di posta si rilancia, così il lavoro riprova.
     */
    public function sendPromotion(string $sessionId, string $personId, bool $toPay): void
    {
        $s = ActivitySession::query()->find($sessionId);
        if ($s === null) {
            return;
        }
        $c = $this->connection();
        $p = $c->table('app.people')->where('id', $personId)->first(['first_name', 'email', 'anonymized_at', 'left_on']);
        if ($p === null || $p->anonymized_at !== null || $p->left_on !== null) {
            return;
        }
        $birth = $this->people->card($personId)['birth_date'] ?? null;
        $minor = is_string($birth) && CarbonImmutable::parse($birth)->addYears(18)->isFuture();
        $about = is_string($p->first_name ?? null) ? $p->first_name : '';
        $to = $p;
        if ($minor) {
            $guardian = $this->people->guardians($personId)[0] ?? null;
            $to = $guardian === null ? null : (object) ['first_name' => $guardian['first_name'], 'email' => $guardian['email']];
        }
        $email = $to !== null && is_string($to->email ?? null) ? $to->email : '';
        if ($to === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        $activity = $this->activities->find($s->activity_id);
        $when = $s->session_date->format('d/m/Y').(is_string($s->start_time) && $s->start_time !== '' ? ', alle ore '.substr($s->start_time, 0, 5) : '');
        $org = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->first(['id', 'name', 'slug']);
        if ($org === null || ! is_string($org->id ?? null)) {
            return;
        }
        $area = $this->areaUrl($org->id, is_string($org->slug ?? null) ? $org->slug : '');
        $cancel = $area === null ? 'scrivi alla segreteria' : "annulla dall'area soci o scrivi alla segreteria";
        $body = $minor
            ? "Si è liberato un posto: ora {$about} ha un posto per {$activity->name} del {$when}. Se non può venire, {$cancel}."
            : "Si è liberato un posto: ora hai un posto per {$activity->name} del {$when}. Se non puoi venire, {$cancel}.";
        $payLine = $area === null ? 'Per il contributo da pagare scrivi alla segreteria.' : 'Il contributo da pagare lo trovi in «Quote», nell\'area soci.';

        // Siamo già dentro un lavoro in coda: la posta parte subito, senza accodarla una seconda volta.
        Notification::route('mail', $email)->notifyNow(new WaitlistPromotedNotification(
            'Ciao '.(is_string($to->first_name ?? null) ? $to->first_name : '').',',
            $body,
            $toPay ? $payLine : null,
            $area,
            is_string($org->name ?? null) ? $org->name : '',
            $area !== null && $this->invites->enabled(DonationInvites::EMAIL) ? $area.'/paga' : null,
        ));
    }

    /** Indirizzo dell'area soci (dominio proprio se verificato), solo se l'associazione ha il pacchetto. */
    /** Contributo di una persona (socio o ospite) senza listino, per il riepilogo prima di prenotare. */
    public function previewFee(Activity $activity, bool $guest): int
    {
        return $this->vat->gross($activity, Pricing::feeFor($activity->fee_cents, $activity->guest_fee_cents, $guest));
    }

    /** Posti liberi della data (null = senza limite). */
    public function freeSeats(ActivitySession $s): ?int
    {
        return SessionRules::free($s->capacity, $this->taken($s->id), $this->activities->find($s->activity_id)->slot_mode === 'single');
    }

    /**
     * Nome e indirizzo dell'area soci dell'associazione corrente (per le email).
     *
     * @return array{name: string, area: string|null}
     */
    public function orgForMail(): array
    {
        $org = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->first(['id', 'name', 'slug']);
        if ($org === null || ! is_string($org->id ?? null)) {
            return ['name' => '', 'area' => null];
        }

        return ['name' => is_string($org->name ?? null) ? $org->name : '', 'area' => $this->areaUrl($org->id, is_string($org->slug ?? null) ? $org->slug : '')];
    }

    private function areaUrl(string $orgId, string $slug): ?string
    {
        if ($slug === '' || ! $this->entitlements->for($orgId)->has(Package::MemberArea)) {
            return null;
        }
        $custom = $this->db->connection('pgsql')->table('core.org_domains')->where('org_id', $orgId)->where('state', 'active')->value('domain');
        $app = config('app.url');
        $scheme = is_string($app) ? parse_url($app, PHP_URL_SCHEME) : null;
        $members = config('saas.members_domain');
        $host = is_string($custom) && $custom !== '' ? $custom : $slug.'.'.(is_string($members) ? $members : 'associazionesemplice.it');

        return (is_string($scheme) ? $scheme : 'https').'://'.$host.'/area';
    }

    /**
     * Incassa una prenotazione in prima nota (contributo attività, con ricevuta), legata all'attività. Senza importo quanto manca.
     *
     * @return string|null il numero di ricevuta
     */
    public function collect(string $bookingId, string $accountId, string $date, ?int $cents, ?PaymentMethod $method, bool $anyway = false): ?string
    {
        $b = $this->booking($bookingId);
        if (! $anyway && $b->status !== 'booked') {
            throw new ActivityError('La prenotazione è annullata.');
        }
        $s = $this->session($b->session_id);
        $activity = $this->activities->find($s->activity_id);
        $cents ??= Pricing::remaining($b->fee_due_cents, $this->settled([$b->id])[$b->id] ?? 0);
        if ($cents <= 0) {
            throw new ActivityError('Non c\'è niente da incassare: indica l\'importo.');
        }
        ['category' => $category, 'donation' => $donation, 'description' => $description] = $this->incomeParts($b, $s, $activity);
        // Prenotata da un socio per un'altra persona: la ricevuta è di chi paga, la voce dice per chi.
        $payer = $b->debtor();

        return $this->connection()->transaction(function () use ($b, $s, $activity, $accountId, $date, $cents, $method, $category, $description, $donation, $anyway, $payer): ?string {
            // Con la prenotazione bloccata si ricalcola quanto manca: due incassi insieme sulla stessa voce non passano entrambi.
            $this->assertWithinDue($b->id, $cents, $anyway);
            $out = $this->ledger->recordIncome(new Income($date, $accountId, [new IncomeLine($category, $cents, $description, $s->session_date->format('Y-m'), $donation ? null : $this->vat->rate($activity))], $method, $payer, true, null, $activity->id));
            foreach ($out['transactions'] as $tx) {
                $this->attachPayment($b->id, $tx);
            }

            return $out['receipt'];
        });
    }

    /**
     * La riga d'incasso di una prenotazione per la cassa della segreteria (PayableDues::line), con i controlli di collect():
     * «non oltre il dovuto» conta anche lo sconto, come assert_within_due del plugin. Non registra niente: il movimento lo
     * scrive la cassa, nella sua transazione, e poi lo collega con attachPayment().
     *
     * @return array{category_id: string, person_id: string, activity_id: string, competence_month: string, description: string, vat_rate: int|null}
     */
    public function dueLine(string $bookingId, int $cents, int $discountCents): array
    {
        if ($cents < 0 || $discountCents < 0 || $cents + $discountCents <= 0) {
            throw new ActivityError('Indica l\'importo.');
        }
        $b = $this->booking($bookingId);
        if ($b->status !== 'booked') {
            throw new ActivityError('La prenotazione è annullata.');
        }
        $s = $this->session($b->session_id);
        $activity = $this->activities->find($s->activity_id);
        ['category' => $category, 'donation' => $donation, 'description' => $description] = $this->incomeParts($b, $s, $activity);
        $this->assertWithinDue($b->id, $cents + $discountCents, false);

        return ['category_id' => $category, 'person_id' => $b->debtor(), 'activity_id' => $activity->id, 'competence_month' => $s->session_date->format('Y-m'), 'description' => $description, 'vat_rate' => $donation ? null : $this->vat->rate($activity)];
    }

    /** Collega un movimento d'incasso già registrato alla prenotazione: da qui conta nel pagato. */
    public function attachPayment(string $bookingId, string $transactionId): void
    {
        $this->connection()->table('app.booking_payments')->insert(['org_id' => $this->context->require()->id, 'transaction_id' => $transactionId, 'booking_id' => $bookingId]);
    }

    /**
     * Gli incassi che contano oggi per queste prenotazioni: quelli registrati per loro, meno quelli passati ad altre con un posto
     * ceduto, più quelli arrivati così (app.booking_payment_moves).
     *
     * @param  list<string>  $bookingIds
     * @return array<string, string> id del movimento => id della prenotazione
     */
    public function paymentLinks(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }
        $c = $this->connection();
        $own = $c->table('app.booking_payments as p')->leftJoin('app.booking_payment_moves as m', 'm.transaction_id', '=', 'p.transaction_id')
            ->whereIn('p.booking_id', $bookingIds)->whereNull('m.transaction_id')->get(['p.transaction_id', 'p.booking_id']);
        $moved = $c->table('app.booking_payment_moves')->whereIn('booking_id', $bookingIds)->get(['transaction_id', 'booking_id']);
        $out = [];
        foreach ([...$own->all(), ...$moved->all()] as $l) {
            if (is_string($l->transaction_id ?? null) && is_string($l->booking_id ?? null)) {
                $out[$l->transaction_id] = $l->booking_id;
            }
        }

        return $out;
    }

    /**
     * Posto ceduto: da qui questi incassi contano per $bookingId. Il legame originale resta scritto.
     *
     * @param  list<string>  $transactionIds
     */
    public function movePayments(array $transactionIds, string $bookingId): void
    {
        $org = $this->context->require()->id;
        $rows = array_map(static fn (string $tx): array => ['org_id' => $org, 'transaction_id' => $tx, 'booking_id' => $bookingId, 'moved_at' => now()], $transactionIds);
        $this->connection()->table('app.booking_payment_moves')->upsert($rows, ['org_id', 'transaction_id'], ['booking_id', 'moved_at']);
    }

    /**
     * Con la prenotazione bloccata (dentro una transazione) si ricalcola quanto manca: due incassi insieme sulla stessa voce
     * non passano entrambi. $cents è quanto la voce conterà come pagata (incassato più sconto).
     */
    private function assertWithinDue(string $bookingId, int $cents, bool $anyway): void
    {
        $locked = SessionBooking::query()->whereKey($bookingId)->lockForUpdate()->first();
        if ($locked === null || (! $anyway && $locked->status !== 'booked')) {
            throw new ActivityError('La prenotazione è annullata.');
        }
        $left = Pricing::remaining($locked->fee_due_cents, $this->settled([$bookingId])[$bookingId] ?? 0);
        if (! $anyway && $cents > $left) {
            throw new ActivityError($left <= 0 ? 'Questa prenotazione risulta già pagata.' : 'L\'importo supera quanto manca da incassare ('.Money::format($left).').');
        }
    }

    /**
     * Voce e descrizione dell'incasso di una prenotazione.
     *
     * @return array{category: string, donation: bool, description: string}
     */
    private function incomeParts(SessionBooking $b, ActivitySession $s, Activity $activity): array
    {
        $fee = $this->ledger->categoryFor(CategoryKind::ActivityFee) ?? throw new ActivityError('Manca la voce «Contributo attività / corso» in prima nota.');
        // Opzione fiscale (spenta di default): il contributo di un socio si incassa come erogazione liberale, senza IVA.
        ['category' => $category, 'donation' => $donation] = $this->memberFees->category($fee, $this->person($b->person_id)['type'] ?? '');
        $list = $b->price_list === null ? null : SessionRules::findList($activity->price_lists, $b->price_list);
        // Prenotata da un socio per un'altra persona: la voce dice per chi.
        $for = $b->debtor() !== $b->person_id ? ' — per '.$this->participantLabel($b) : '';
        $description = mb_substr(MemberFeeOption::description($donation, $activity->kind, $activity->name, $s->session_date->format('d/m/Y')).($list !== null ? ' · '.$list['label'] : '').$for, 0, 255);

        return ['category' => $category, 'donation' => $donation, 'description' => $description];
    }

    /**
     * Incassato per prenotazione (movimenti non stornati): i soldi davvero versati, quelli che si possono restituire.
     *
     * @param  list<string>  $bookingIds
     * @return array<string, int>
     */
    public function paid(array $bookingIds): array
    {
        return $this->payments($bookingIds, false);
    }

    /**
     * Quanto conta come pagato per prenotazione: incassato più sconto (come il plugin). Per il dovuto, «quanto resta».
     *
     * @param  list<string>  $bookingIds
     * @return array<string, int>
     */
    public function settled(array $bookingIds): array
    {
        return $this->payments($bookingIds, true);
    }

    /**
     * @param  list<string>  $bookingIds
     * @return array<string, int>
     */
    private function payments(array $bookingIds, bool $withDiscount): array
    {
        if ($bookingIds === []) {
            return [];
        }
        $txs = $this->paymentLinks($bookingIds);
        $ids = array_keys($txs);
        $out = [];
        foreach ($withDiscount ? $this->ledger->settledAmounts($ids) : $this->ledger->liveAmounts($ids) as $tx => $cents) {
            $out[$txs[$tx]] = ($out[$txs[$tx]] ?? 0) + $cents;
        }

        return $out;
    }

    /**
     * @param  array{id: string, name: string, type: string}  $person
     * @return array{fee_due_cents: int, price_list: string|null, package_entries: int, package_of: string|null}
     */
    private function price(Activity $activity, array $person, ?string $priceList, bool $usePackage): array
    {
        if ($usePackage) {
            $open = $this->openPackages($person['id'], $activity->id);
            $pk = $open[0] ?? throw new ActivityError($person['name'].' non ha un pacchetto con ingressi liberi per questa attività.');
            $key = SessionBooking::query()->whereKey($pk['id'])->value('price_list');

            return ['fee_due_cents' => 0, 'price_list' => is_string($key) ? $key : null, 'package_entries' => 0, 'package_of' => $pk['id']];
        }
        if ($priceList !== null && $priceList !== '') {
            $l = SessionRules::findList($activity->price_lists, $priceList) ?? throw new ActivityError('Listino non trovato per questa attività.');

            return ['fee_due_cents' => $this->vat->gross($activity, $l['cents']), 'price_list' => $l['key'], 'package_entries' => $l['entries'] > 1 ? $l['entries'] : 0, 'package_of' => null];
        }

        return ['fee_due_cents' => $this->vat->gross($activity, Pricing::feeFor($activity->fee_cents, $activity->guest_fee_cents, $person['type'] === MemberType::Guest->value)),
            'price_list' => null, 'package_entries' => 0, 'package_of' => null];
    }

    private function bookable(string $activityId): Activity
    {
        $a = $this->activities->find($activityId);
        if (! $a->kind->usesSessions()) {
            throw new ActivityError('Le date con prenotazione ci sono solo negli eventi con prenotazioni.');
        }
        if ($a->archived_at !== null) {
            throw new ActivityError('L\'attività è archiviata.');
        }

        return $a;
    }

    /** Turno «uno alla volta» già preso da chi non è $owner né prenotato da $owner. */
    private function slotTakenByOthers(string $sessionId, string $owner): bool
    {
        return $this->connection()->table('app.session_bookings')->where('session_id', $sessionId)->where('status', 'booked')
            ->whereRaw('coalesce(booked_by, person_id) <> ?', [$owner])->exists();
    }

    private function taken(string $sessionId): int
    {
        return SessionBooking::query()->where('session_id', $sessionId)->where('status', 'booked')->count();
    }

    /**
     * Ingressi usati di ogni pacchetto (la prenotazione che l'ha comprato conta come uno).
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private function packageUsed(array $ids): array
    {
        $out = array_fill_keys($ids, 1);
        foreach ($this->countBy('app.session_bookings', 'package_of', $ids, 'booked') as $id => $n) {
            $out[$id] = 1 + $n;
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private function countBy(string $table, string $column, array $ids, string $status): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->connection()->table($table)->whereIn($column, $ids)->where('status', $status)->groupBy($column)->select([$column.' as k'])->selectRaw('count(*) AS n')->get() as $r) {
            if (is_string($r->k ?? null)) {
                $out[$r->k] = is_numeric($r->n ?? null) ? (int) $r->n : 0;
            }
        }

        return $out;
    }

    /** @return array{id: string, name: string, type: string}|null */
    private function person(string $id): ?array
    {
        return Str::isUuid($id) ? ($this->people([$id])[$id] ?? null) : null;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string, type: string}>
     */
    private function people(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->connection()->table('app.people')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'first_name', 'last_name', 'type']) as $p) {
            if (is_string($p->id ?? null) && is_string($p->type ?? null)) {
                $out[$p->id] = ['id' => $p->id, 'name' => self::name($p->last_name ?? null, $p->first_name ?? null), 'type' => $p->type];
            }
        }

        return $out;
    }

    /** «10:30» (o «10:30:00») in minuti dalla mezzanotte. */
    private static function clock(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /**
     * Competenza degli incassi di una prenotazione: l'anno fiscale della data dell'evento (decisione del titolare del 7/12/2026: «il
     * problema è solo per anni fiscali diversi»). I movimenti non si modificano (transaction_guard), quindi una prenotazione pagata si
     * sposta liberamente dentro lo stesso anno fiscale; verso un altro anno si annulla e si prenota di nuovo.
     */
    private function sameCompetence(ActivitySession $from, ActivitySession $to): bool
    {
        return $this->ledger->fiscalYearOf($from->session_date->format('Y-m-d')) === $this->ledger->fiscalYearOf($to->session_date->format('Y-m-d'));
    }

    private function otherYearMessage(ActivitySession $from): string
    {
        return 'Gli incassi di questa prenotazione sono di competenza dell\'anno fiscale '.$this->ledger->fiscalYearOf($from->session_date->format('Y-m-d'))
            .': si sposta solo su una data dello stesso anno fiscale. Per un altro anno annullala e prenotala di nuovo.';
    }

    private static function name(mixed $last, mixed $first): string
    {
        return trim((is_string($last) ? $last : '').' '.(is_string($first) ? $first : ''));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
