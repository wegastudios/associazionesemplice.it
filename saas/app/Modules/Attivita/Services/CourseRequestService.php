<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Attivita\Contracts\CourseRequests;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\EnrollmentRequest;
use App\Modules\Attivita\Rules\CourseSchedule;
use App\Modules\Attivita\Rules\CourseSlots;
use App\Modules\Attivita\Rules\Pricing;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgTexts;
use App\Modules\Soci\Contracts\GroupPeople;
use App\Modules\Soci\Contracts\MemberProfiles;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\People;
use App\Modules\Soci\Contracts\PeopleError;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Iscrizione ai corsi per più persone (dal plugin: course_group, course_member_request, enroll_request, approve_group,
 * do_course_leave). Dall'area soci si chiede l'iscrizione per sé, per i minori di cui si è tutori, per i propri ospiti (anche
 * nuovi) e per altri soci adulti indicati con cognome e numero di tessera; la segreteria approva una per una o tutte insieme.
 * L'iscrizione parte dal mese in corso. Chi iscrive un altro socio adulto ne paga il primo mese (decisione del titolare
 * 26/11/2026), poi paga la persona, che si può ritirare dalla sua area soci.
 *
 * Come nella prenotazione per più persone, gli altri soci non si possono scoprire: un solo rifiuto per ogni motivo e i
 * tentativi falliti contati per socio e per indirizzo (gli stessi contatori della prenotazione).
 *
 * @phpstan-import-type Selection from CourseRequests
 */
final readonly class CourseRequestService implements CourseRequests
{
    public const OTHER_FAIL = 'Non è stato possibile iscrivere una delle persone indicate: controlla cognome e numero di tessera. Non è stata inviata nessuna richiesta.';

    private const FAILS_PER_MEMBER = 5;

    private const FAILS_PER_IP = 20;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ActivityService $activities,
        private SessionService $sessions,
        private ActivityVat $vat,
        private GroupPeople $groupPeople,
        private MemberProfiles $profiles,
        private Members $members,
        private People $people,
        private OrgContacts $contacts,
        private RateLimiter $limiter,
        private AuditLog $audit,
        private CourseSlotService $slots,
        private Features $features,
    ) {}

    public function courses(string $actorId): array
    {
        $month = self::month();
        $mine = $this->ownPeople($actorId);
        $ids = array_keys($mine);
        $enrolled = Enrollment::query()->whereIn('person_id', $ids)->whereNull('end_month')->get(['activity_id', 'person_id'])
            ->map(static fn (Enrollment $e): string => $e->activity_id.':'.$e->person_id)->all();
        $waiting = EnrollmentRequest::query()->whereIn('person_id', $ids)->where('status', 'waiting')->get(['activity_id', 'person_id'])
            ->map(static fn (EnrollmentRequest $r): string => $r->activity_id.':'.$r->person_id)->all();
        $out = [];
        foreach ($this->open($month) as $a) {
            $people = [];
            // Corsi a turno fisso (PR 5): il turno di chi è già iscritto.
            $turns = $this->slotsOpen($a) ? $this->slots->nextLabels($a, array_values(array_filter($ids, static fn (string $id): bool => in_array($a->id.':'.$id, $enrolled, true)))) : [];
            // Corsi con il turno da prenotare (PR 6): le prossime lezioni di chi è iscritto, con il turno prenotato.
            $weekly = $this->weeklyOpen($a);
            foreach ($mine as $p) {
                $key = $a->id.':'.$p['id'];
                $in = in_array($key, $enrolled, true);
                $people[] = ['id' => $p['id'], 'name' => $p['id'] === $actorId ? 'Io' : $p['name'], 'me' => $p['id'] === $actorId,
                    'state' => $in ? 'enrolled' : (in_array($key, $waiting, true) ? 'waiting' : null), 'slot' => $turns[$p['id']] ?? null,
                    'lessons' => $weekly && $in ? $this->slots->upcoming($a, $p['id']) : null];
            }
            $out[] = ['id' => $a->id, 'name' => $a->name, 'fee' => $this->fee($a, false), 'guest_fee' => $this->fee($a, true), 'lessons_text' => $this->lessonsText($a), 'schedule' => CourseSchedule::label($a->schedule) ?: null,
                'slots' => $this->slotsOpen($a) ? $this->slots->options($a, CourseSlots::enrollFrom($month, now('Europe/Rome')->toDateString())) : null,
                'weekly' => $weekly, 'share' => TrialService::shares($a), 'people' => $people];
        }

        return $out;
    }

    public function request(string $activityId, string $actorId, array $sel, string $ip, ?string $slot = null): int
    {
        $n = ($sel['me'] ? 1 : 0) + count($sel['people']) + count($sel['new_guests']) + count($sel['others']);
        if ($n < 1) {
            throw new ActivityError('Scegli almeno una persona da iscrivere.');
        }
        if ($n > self::MAX) {
            throw new ActivityError('Puoi iscrivere al massimo '.self::MAX.' persone per volta.');
        }
        if ($sel['others'] !== [] && ($this->limiter->tooManyAttempts($this->memberKey($actorId), self::FAILS_PER_MEMBER) || $this->limiter->tooManyAttempts($this->ipKey($ip), self::FAILS_PER_IP))) {
            throw new ActivityError(GroupBookingService::TOO_MANY);
        }
        $activity = null;
        foreach ($this->open(self::month()) as $a) {
            if ($a->id === $activityId) {
                $activity = $a;
            }
        }
        if ($activity === null) {
            throw new ActivityError('Corso non disponibile.');
        }
        if (($sel['new_guests'] !== [] || $sel['others'] !== []) && ! $this->members->isActive($actorId)) {
            throw new ActivityError('La tua tessera non è valida: non puoi iscrivere altre persone. Rinnova la quota in segreteria o dalla tua area soci.');
        }
        // Corso a turno fisso (PR 5): il turno chiesto, libero per tutte le persone chieste insieme. Vuoto = sceglie la segreteria.
        $pick = $this->slotsOpen($activity) ? CourseSlots::parse($slot) : null;
        $slot = null;
        if ($pick !== null) {
            $left = $this->slots->fixedLeft($activity, $pick[0], $pick[1], CourseSlots::enrollFrom(self::month(), now('Europe/Rome')->toDateString()));
            if ($left < 1 || (CourseSlotService::seats($activity) > 1 && $left < $n)) {
                throw new ActivityError('Il turno scelto non ha più posto: scegline un altro.');
            }
            $slot = $pick[0].'|'.$pick[1];
        }

        $allowed = $this->ownPeople($actorId);
        $wanted = array_values(array_unique(array_merge($sel['me'] ? [$actorId] : [], $sel['people'])));
        $own = [];
        $errors = [];
        foreach ($wanted as $pid) {
            $p = $allowed[$pid] ?? null;
            if ($p === null) {
                $errors[] = 'Persona non trovata.';

                continue;
            }
            if ($this->busy($activity->id, $pid)) {
                $errors[] = ($pid === $actorId ? 'Tu' : $p['name']).': '.($pid === $actorId ? 'sei già iscritto o c\'è già una richiesta per questo corso.' : 'è già iscritto o c\'è già una richiesta per questo corso.');

                continue;
            }
            $own[] = $pid;
        }
        $names = [];
        foreach ($sel['new_guests'] as $g) {
            $label = trim($g['first']);
            $key = mb_strtolower(trim($g['first'].' '.$g['last']));
            if (isset($names[$key])) {
                $errors[] = $label.': compare due volte tra gli ospiti nuovi.';

                continue;
            }
            $names[$key] = true;
            foreach ($this->groupPeople->guestErrors($actorId, $g['first'], $g['last'], $g['phone']) as $e) {
                $errors[] = $label !== '' ? $label.': '.$e : $e;
            }
        }
        if ($errors !== []) {
            throw new ActivityError(implode(' ', array_values(array_unique($errors))));
        }

        // Da qui in poi ogni motivo di rifiuto degli altri soci dà la stessa frase.
        $others = [];
        foreach ($sel['others'] as $o) {
            $m = $this->groupPeople->otherMember($o['last'], $o['card'], $actorId, now('Europe/Rome')->toDateString());
            if ($m === null || in_array($m['id'], $own, true) || in_array($m['id'], $others, true) || $this->busy($activity->id, $m['id'])) {
                $this->failed(count($sel['others']), $actorId, $ip);
            }
            $others[] = $m['id'];
        }

        $group = $n > 1 ? bin2hex(random_bytes(8)) : null;
        try {
            $count = $this->connection()->transaction(function () use ($activity, $actorId, $sel, $own, $others, $group, $slot): int {
                $ids = $own;
                foreach ($sel['new_guests'] as $g) {
                    $ids[] = $this->groupPeople->createGuest($actorId, $g['first'], $g['last'], $g['phone'], $g['email'] !== '' ? $g['email'] : null);
                }
                foreach ([...$ids, ...$others] as $pid) {
                    EnrollmentRequest::query()->create(['activity_id' => $activity->id, 'person_id' => $pid, 'booked_by' => $pid !== $actorId ? $actorId : null,
                        'group_key' => $group, 'status' => 'waiting', 'slot' => $slot]);
                    $this->audit->record('enrollment_request.created', 'app.activities', $activity->id, ['person_id' => $pid] + ($pid !== $actorId ? ['booked_by' => $actorId] : []));
                }

                return count($ids) + count($others);
            });
        } catch (PeopleError $e) {
            throw new ActivityError($e->getMessage());
        }
        $this->staffMail($activity, $count);

        return $count;
    }

    /**
     * Richieste in attesa di un corso, nell'ordine di arrivo, per la scheda dell'attività.
     *
     * @return list<array{id: string, name: string, type: string, asked_by: string|null, asked_on: string, group: string|null, group_size: int}>
     */
    public function waiting(string $activityId): array
    {
        $rows = EnrollmentRequest::query()->where('activity_id', $activityId)->where('status', 'waiting')->orderBy('created_at')->orderBy('id')->get();
        $sizes = [];
        foreach ($rows as $r) {
            if ($r->group_key !== null) {
                $sizes[$r->group_key] = ($sizes[$r->group_key] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $p = $this->person($r->person_id);
            $by = $r->booked_by === null ? null : $this->person($r->booked_by);
            $out[] = [
                'id' => $r->id,
                'name' => $p === null ? 'Persona non trovata' : trim($p['first_name'].' '.$p['last_name']),
                'type' => $p !== null && MemberType::from($p['type'])->isMember() ? 'socio' : 'ospite',
                'asked_by' => $by === null ? null : trim($by['first_name'].' '.$by['last_name']),
                'asked_on' => $r->created_at->setTimezone('Europe/Rome')->format('d/m/Y'),
                'group' => $r->group_key !== null && ($sizes[$r->group_key] ?? 0) > 1 ? $r->group_key : null,
                'group_size' => $r->group_key !== null ? ($sizes[$r->group_key] ?? 0) : 0,
            ];
        }

        return $out;
    }

    /** La segreteria approva: iscrizione dal mese in corso; per un altro socio adulto il primo mese lo paga chi l'ha iscritto. */
    public function approve(string $activityId, string $requestId, ?string $userId): string
    {
        $slotNote = '';
        $r = $this->connection()->transaction(function () use ($activityId, $requestId, $userId, &$slotNote): EnrollmentRequest {
            $r = EnrollmentRequest::query()->where('activity_id', $activityId)->whereKey($requestId)->lockForUpdate()->first();
            if ($r === null || $r->status !== 'waiting') {
                throw new ActivityError('Richiesta non trovata o già gestita.');
            }
            $month = self::month();
            try {
                $e = $this->activities->enroll($r->activity_id, $r->person_id, $month);
            } catch (ActivityError $e) {
                throw new ActivityError('Non è stato possibile iscrivere: '.$e->getMessage(), 0, $e);
            }
            // Il turno fisso chiesto si assegna se è ancora libero; altrimenti si sceglie dalla scheda del corso.
            $pick = CourseSlots::parse($r->slot);
            if ($pick !== null) {
                try {
                    $this->slots->assign($this->activities->find($r->activity_id), $r->person_id, $pick[0], $pick[1],
                        CourseSlots::enrollFrom($e->start_month, now('Europe/Rome')->toDateString()), $r->group_key, $r->booked_by, $userId);
                } catch (ActivityError) {
                    $slotNote = ' Il turno chiesto non è più libero: assegnalo dalla scheda del corso.';
                }
            }
            if ($this->otherAdult($r)) {
                $this->activities->setMonthPayer($r->activity_id, $r->person_id, (string) $r->booked_by, $month);
            }
            $r->fill(['status' => 'approved', 'decided_at' => now(), 'decided_by' => $userId])->save();
            $this->audit->record('enrollment_request.approved', 'app.activities', $r->activity_id, ['person_id' => $r->person_id]);

            return $r;
        });
        $other = $this->otherAdult($r);
        $this->approvedMails($r, $other);

        return ($other ? 'Richiesta approvata: il socio è iscritto al corso; il primo mese lo paga chi l\'ha iscritto.' : 'Richiesta approvata: la persona è iscritta al corso.').$slotNote;
    }

    /** Il corso a turno fisso accetta il turno nella richiesta (con l'interruttore acceso). */
    private function slotsOpen(Activity $a): bool
    {
        return CourseSlotService::fixed($a) && $this->features->enabled(Feature::Shifts);
    }

    /** Il corso ha il turno da prenotare a ogni lezione (con l'interruttore acceso). */
    private function weeklyOpen(Activity $a): bool
    {
        return CourseSlotService::on($a) && CourseSlotService::mode($a) === CourseSlots::WEEKLY && $this->features->enabled(Feature::Shifts);
    }

    public function bookSlot(string $activityId, string $actorId, string $personId, string $date, ?string $start): string
    {
        $a = Activity::query()->whereKey($activityId)->whereNull('archived_at')->first();
        if ($a === null || ! $this->weeklyOpen($a)) {
            throw new ActivityError('Corso non disponibile.');
        }
        if (! isset($this->ownPeople($actorId)[$personId])) {
            throw new ActivityError('Puoi prenotare il turno solo per te, per i minori di cui sei tutore e per i tuoi ospiti.');
        }
        $day = date('d/m/Y', (int) strtotime($date));
        if ($start === null) {
            $this->slots->unbook($a->id, $personId, $date);

            return 'Turno del '.$day.' tolto.';
        }
        $this->slots->book($a, $personId, $date, $start, null, $personId === $actorId ? null : $actorId);

        return 'Turno del '.$day.' prenotato alle '.$start.'.';
    }

    /** «Approva tutte»: le richieste ancora in attesa inviate insieme. */
    public function approveGroup(string $activityId, string $groupKey, ?string $userId): string
    {
        $ids = preg_match('/^[a-f0-9]{16}$/', $groupKey) === 1
            ? array_values(EnrollmentRequest::query()->where('activity_id', $activityId)->where('group_key', $groupKey)->where('status', 'waiting')->orderBy('created_at')->orderBy('id')->get()
                ->map(static fn (EnrollmentRequest $r): string => $r->id)->all())
            : [];
        if ($ids === []) {
            throw new ActivityError('Nessuna richiesta del gruppo è ancora in attesa.');
        }
        $ok = 0;
        $bad = [];
        foreach ($ids as $id) {
            try {
                $this->approve($activityId, $id, $userId);
                $ok++;
            } catch (ActivityError $e) {
                $bad[] = $e->getMessage();
            }
        }

        return 'Approvate '.$ok.' richieste su '.count($ids).'.'.($bad !== [] ? ' '.implode(' ', array_values(array_unique($bad))) : '');
    }

    /** La segreteria rifiuta: lo sa chi ha fatto la richiesta. Gli ospiti creati restano. */
    public function reject(string $activityId, string $requestId, ?string $userId): string
    {
        $r = EnrollmentRequest::query()->where('activity_id', $activityId)->whereKey($requestId)->where('status', 'waiting')->first()
            ?? throw new ActivityError('Richiesta non trovata o già gestita.');
        $r->fill(['status' => 'rejected', 'decided_at' => now(), 'decided_by' => $userId])->save();
        $this->audit->record('enrollment_request.rejected', 'app.activities', $r->activity_id, ['person_id' => $r->person_id]);
        $for = $r->booked_by !== null ? ' per '.$this->whoFor($r) : '';
        $activity = $this->activities->find($r->activity_id);
        $this->mail($r->requester(), 'Richiesta non accolta: '.$activity->name, [
            'purtroppo la tua richiesta di iscrizione'.$for.' al corso «'.$activity->name.'» non è stata accolta. Per informazioni scrivi alla segreteria.',
        ]);

        return 'Richiesta rifiutata: chi l\'ha fatta è stato avvisato.';
    }

    public function withdraw(string $activityId, string $personId): string
    {
        $e = Enrollment::query()->where('activity_id', $activityId)->where('person_id', $personId)->whereNull('end_month')->first();
        if ($e === null || $e->paid_by === null || $e->paid_by === $personId) {
            throw new ActivityError('Per ritirarti da questo corso scrivi alla segreteria.');
        }
        $activity = $this->activities->find($activityId);
        // Resta iscritto fino alla fine del mese in corso o dell'ultimo mese già pagato, se è dopo.
        $last = self::month();
        foreach ($this->activities->status($activity) as $s) {
            if ($s['person_id'] === $personId) {
                foreach ($s['summary']['months'] as $m) {
                    if ($m['month'] > $last && $m['due'] > 0 && $m['missing'] <= 0) {
                        $last = $m['month'];
                    }
                }
            }
        }
        $this->activities->unenroll($activityId, $personId, $last);
        $this->audit->record('activity.withdrawn', 'app.activities', $activityId, ['person_id' => $personId, 'last_month' => $last]);
        $this->mail((string) $e->paid_by, 'Ritiro dal corso: '.$activity->name, [
            $this->whoLabel($personId).' si è ritirato dal corso «'.$activity->name.'», che avevi chiesto per lui. Il mese a tuo carico resta dovuto come prima; per un contributo già versato scrivi alla segreteria.',
        ]);

        return 'Fatto: resti iscritto fino a '.mb_strtolower(ActivityService::monthLabel($last)).', poi non devi più nulla.';
    }

    public function enrolledByOthers(string $personId): array
    {
        $out = [];
        foreach (Enrollment::query()->where('person_id', $personId)->whereNotNull('paid_by')->where('paid_by', '<>', $personId)->get() as $e) {
            $a = Activity::query()->find($e->activity_id);
            if ($a instanceof Activity && $a->archived_at === null && $e->paid_by_until !== null && ($e->end_month === null || $e->end_month >= self::month())) {
                $out[] = ['activity_id' => $a->id, 'activity' => $a->name, 'month' => mb_strtolower(ActivityService::monthLabel($e->paid_by_until)), 'open' => $e->end_month === null];
            }
        }

        return $out;
    }

    public function paidForOthers(string $payerId): array
    {
        $out = [];
        foreach ($this->activities->paidBy($payerId) as $e) {
            $a = Activity::query()->find($e->activity_id);
            if ($a instanceof Activity && $a->archived_at === null && $e->paid_by_until !== null) {
                $out[] = ['activity' => $a->name, 'who' => $this->whoLabel($e->person_id), 'month' => mb_strtolower(ActivityService::monthLabel($e->paid_by_until))];
            }
        }

        return $out;
    }

    /**
     * Corsi a cui si può chiedere l'iscrizione: corsi non archiviati il cui anno comprende il mese in corso.
     *
     * @return list<Activity>
     */
    private function open(string $month): array
    {
        $out = [];
        foreach (Activity::query()->where('kind', ActivityKind::Course->value)->whereNull('archived_at')->orderBy('name')->get() as $a) {
            if (in_array($month, $this->activities->year($a)['months'], true)) {
                $out[] = $a;
            }
        }

        return $out;
    }

    /**
     * Le persone di chi chiede: lui, i minori di cui è tutore e i suoi ospiti.
     *
     * @return array<string, array{id: string, name: string}>
     */
    private function ownPeople(string $actorId): array
    {
        $out = [];
        foreach ($this->profiles->profiles($actorId) as $p) {
            $out[$p['id']] = ['id' => $p['id'], 'name' => $p['name']];
        }
        foreach ($this->groupPeople->guestsOf($actorId) as $g) {
            $out[$g['id']] = ['id' => $g['id'], 'name' => $g['name'].' (ospite)'];
        }

        return $out;
    }

    /** Già iscritta al corso o con una richiesta in attesa. */
    private function busy(string $activityId, string $personId): bool
    {
        return Enrollment::query()->where('activity_id', $activityId)->where('person_id', $personId)->whereNull('end_month')->exists()
            || EnrollmentRequest::query()->where('activity_id', $activityId)->where('person_id', $personId)->where('status', 'waiting')->exists();
    }

    /** La richiesta è per un altro socio adulto (non sé stessi, non un ospite, non un minore di chi l'ha chiesta). */
    private function otherAdult(EnrollmentRequest $r): bool
    {
        if ($r->booked_by === null || $r->booked_by === $r->person_id) {
            return false;
        }
        $p = $this->person($r->person_id);
        if ($p === null || ! MemberType::from($p['type'])->isMember()) {
            return false;
        }
        foreach ($this->people->guardians($r->person_id) as $g) {
            if ($g['id'] === $r->booked_by) {
                return false;
            }
        }

        return true;
    }

    /** Nome, cognome e tessera dell'altro socio per chi paga (decisione dell'Audit 30/11: a chi paga il nome vero). */
    private function whoLabel(string $personId): string
    {
        $p = $this->person($personId);
        $name = $p === null ? '' : trim($p['first_name'].' '.$p['last_name']);
        $card = $this->groupPeople->cardOf($personId);
        if ($card === null) {
            return $name !== '' ? $name : 'La persona iscritta';
        }

        return ($name !== '' ? $name.', ' : '').OrgTexts::say('socio con tessera n. {numero}', ['numero' => $card]);
    }

    private function whoFor(EnrollmentRequest $r): string
    {
        if ($this->otherAdult($r)) {
            return $this->whoLabel($r->person_id);
        }
        $p = $this->person($r->person_id);

        return $p === null ? 'un\'altra persona' : trim($p['first_name'].' '.$p['last_name']);
    }

    private function approvedMails(EnrollmentRequest $r, bool $other): void
    {
        $activity = $this->activities->find($r->activity_id);
        $month = mb_strtolower(ActivityService::monthLabel(self::month()));
        if ($other) {
            $payer = $this->person((string) $r->booked_by);
            $payerName = $payer === null ? OrgTexts::say('Un altro socio') : trim($payer['first_name'].' '.$payer['last_name']);
            $this->mail($r->person_id, OrgTexts::say('Sei iscritto al corso: {attivita}', ['attivita' => $activity->name]), [
                OrgTexts::say('{chi} ti ha iscritto al corso «{attivita}», dal mese di {mese}. Il primo mese lo paga chi ti ha iscritto; dal mese dopo il contributo è a tuo carico e lo trovi nella tua area soci.', ['chi' => $payerName, 'attivita' => $activity->name, 'mese' => $month]),
                OrgTexts::say('Se non vuoi partecipare, ritirati dalla tua area soci: dal mese dopo non devi più nulla.'),
            ]);
            $this->mail((string) $r->booked_by, OrgTexts::say('Iscrizione approvata: {attivita}', ['attivita' => $activity->name]), [
                OrgTexts::say('l\'iscrizione al corso «{attivita}» per {chi} è stata approvata. Il mese di {mese} è a tuo carico e lo trovi da pagare nella tua area soci; dal mese dopo paga la persona iscritta.', ['attivita' => $activity->name, 'chi' => $this->whoLabel($r->person_id), 'mese' => $month]),
            ]);

            return;
        }
        $for = $r->booked_by !== null ? ' di '.$this->whoFor($r) : '';
        $this->mail($r->requester(), OrgTexts::say('Iscrizione approvata: {attivita}', ['attivita' => $activity->name]), [
            OrgTexts::say('la richiesta di iscrizione{di_chi} al corso «{attivita}» è stata approvata: {stato} dal mese di {mese}. Trovi il corso nella tua area soci.',
                ['di_chi' => $for, 'attivita' => $activity->name, 'stato' => $for !== '' ? 'è iscritto' : 'sei iscritto', 'mese' => $month]),
        ]);
    }

    private function staffMail(Activity $activity, int $n): void
    {
        try {
            $office = $this->contacts->all()['email'] ?? null;
            if (! is_string($office) || filter_var($office, FILTER_VALIDATE_EMAIL) === false) {
                return;
            }
            ['name' => $org] = $this->sessions->orgForMail();
            $app = config('app.url');
            $url = (is_string($app) ? rtrim($app, '/') : '').'/gestionale/attivita/'.$activity->id;
            $who = $n > 1 ? 'di '.$n.' persone, inviate insieme da un socio,' : 'di un socio';
            Notification::route('mail', $office)->notify(new GroupBookingNotification('Richiesta di iscrizione da approvare: '.$activity->name, 'Ciao,', [
                'è arrivata la richiesta di iscrizione '.$who.' al corso «'.$activity->name.'». Esaminala dalla scheda dell\'attività.',
            ], $url, $org, 'Apri la scheda dell\'attività'));
        } catch (Throwable $e) {
            report($e); // le richieste sono registrate: un errore di posta non le annulla
        }
    }

    /** @param  list<string>  $lines */
    private function mail(string $personId, string $subject, array $lines): void
    {
        try {
            $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'email']);
            $email = self::field($p, 'email');
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return;
            }
            ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
            Notification::route('mail', $email)->notify(new GroupBookingNotification($subject, 'Ciao '.self::field($p, 'first_name').',', $lines, $area, $org));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function failed(int $count, string $actorId, string $ip): never
    {
        for ($i = 0; $i < max(1, $count); $i++) {
            $this->limiter->hit($this->memberKey($actorId), 600);
            $this->limiter->hit($this->ipKey($ip), 3600);
        }
        $this->audit->record('enrollment_request.other_member_failed', null, null, ['attempts' => $count]);

        throw new ActivityError(self::OTHER_FAIL);
    }

    /** Gli stessi contatori della prenotazione per più persone: i tentativi sugli altri soci si sommano. */
    private function memberKey(string $actorId): string
    {
        return 'group-other-fail:m:'.$this->context->require()->id.':'.$actorId;
    }

    private function ipKey(string $ip): string
    {
        return 'group-other-fail:ip:'.hash('sha256', $ip);
    }

    private function fee(Activity $a, bool $guest): string
    {
        $cents = $this->vat->gross($a, Pricing::feeFor($a->fee_cents, $a->guest_fee_cents, $guest));
        $per = match ($a->billing) {
            Billing::Monthly => ' al mese',
            Billing::Quarterly => ' al trimestre',
            Billing::Lessons => ' a lezione',
            Billing::Once => '',
        };

        return $cents === 0 ? 'gratuito' : Money::format($cents).$per;
    }

    /**
     * Nome, cognome e tipo (in chiaro nell'anagrafica), senza aprire i dati cifrati.
     *
     * @return array{first_name: string, last_name: string, type: string}|null
     */
    private function person(string $id): ?array
    {
        $p = $this->connection()->table('app.people')->where('id', $id)->first(['first_name', 'last_name', 'type']);
        if ($p === null) {
            return null;
        }

        return ['first_name' => self::field($p, 'first_name'), 'last_name' => self::field($p, 'last_name'),
            'type' => self::field($p, 'type') !== '' ? self::field($p, 'type') : MemberType::Guest->value];
    }

    /** Corsi a lezioni: «Questo mese: N lezioni, X · Il mese prossimo: M lezioni, Y» (prezzo dei soci, come nel plugin). */
    private function lessonsText(Activity $a): ?string
    {
        if (! CourseMonths::applies($a)) {
            return null;
        }
        $cm = app(CourseMonths::class);
        $price = $this->vat->gross($a, Pricing::feeFor($a->fee_cents, $a->guest_fee_cents, false));
        $parts = [];
        foreach (['Questo mese' => now('Europe/Rome')->format('Y-m'), 'Il mese prossimo' => now('Europe/Rome')->startOfMonth()->addMonth()->format('Y-m')] as $label => $m) {
            $n = count($cm->fixed($a, $m) ?? $cm->live($a, $m));
            $parts[] = $label.': '.$n.($n === 1 ? ' lezione, ' : ' lezioni, ').Money::format($n * $price);
        }

        return implode(' · ', $parts);
    }

    private static function month(): string
    {
        return now('Europe/Rome')->format('Y-m');
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }

    /** Un campo di testo di una riga letta dal database (vuoto se la riga o il campo mancano). */
    private static function field(?object $row, string $key): string
    {
        $v = $row === null ? null : (get_object_vars($row)[$key] ?? null);

        return is_string($v) ? $v : '';
    }
}
