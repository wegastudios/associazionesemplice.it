<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Rules\PaymentCalc;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;

/**
 * Giorni di prova gratuiti dei corsi (dal plugin, Trials.php). La prova si registra (persona, corso, giorno) ma non crea
 * iscrizione né debito. Chi non è socio non è coperto dall'assicurazione dell'associazione: la segreteria registra che la
 * persona, o chi ne è responsabile, ne ha preso visione (consulente, 27/11/2026).
 *
 * Nei corsi mensili con «first_month» = share chi si iscrive a mese iniziato paga in proporzione alle lezioni che restano:
 * dal giorno della prova se l'ha fatta nel mese, altrimenti dal giorno dell'iscrizione. La proporzione si fissa
 * all'iscrizione. Per il trimestre e il pagamento unico l'importo resta intero.
 *
 * @phpstan-type Fields array{trial_from: string|null, trial_left: int|null, trial_total: int|null}
 */
final readonly class TrialService
{
    /** Massimo di giorni di prova per corso. */
    public const MAX_DAYS = 30;

    public const INSURANCE = 'Chi non è socio non è coperto dall\'assicurazione dell\'associazione.';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Members $members,
        private AuditLog $audit,
    ) {}

    /**
     * Registra un giorno di prova. Oltre i giorni previsti dal corso non si blocca: chi registra legge l'avviso.
     *
     * @return string avviso ('' se non c'è)
     */
    public function add(string $activityId, string $personId, string $date, bool $insuranceAck, ?string $userId): string
    {
        $a = Activity::query()->find($activityId) ?? throw new ActivityError('Attività non trovata.');
        if ($a->kind !== ActivityKind::Course) {
            throw new ActivityError('La prova gratuita vale per i corsi.');
        }
        if ($a->trial_days < 1) {
            throw new ActivityError('Questo corso non prevede giorni di prova: si impostano nei dati del corso.');
        }
        $person = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->first(['type']);
        if ($person === null || ! is_string($person->type ?? null)) {
            throw new ActivityError('Persona non trovata.');
        }
        if ($person->type === MemberType::Guardian->value) {
            throw new ActivityError('Un genitore o tutore non socio non partecipa alle attività: registra la prova del minore.');
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dt === false || $dt->format('Y-m-d') !== $date) {
            throw new ActivityError('Data non valida.');
        }
        if ($date > now()->toDateString()) { // si registra a prova fatta: una prova futura non darebbe il giorno da cui pagare
            throw new ActivityError('La prova si registra nel giorno stesso o dopo, non in anticipo.');
        }
        $year = $this->members->socialYearInfo($a->social_year);
        if ($year === null || ! in_array(substr($date, 0, 7), $year['months'], true)) {
            throw new ActivityError('La data della prova è fuori dall\'anno di questo corso.');
        }
        if ($a->weekdays !== [] && ! in_array($date, self::courseDates($a, $date, $date), true)) {
            throw new ActivityError('In quel giorno il corso non ha lezione.');
        }
        $m = substr($date, 0, 7);
        $e = Enrollment::query()->where('activity_id', $a->id)->where('person_id', $personId)->first();
        if ($e !== null && $e->start_month <= $m && ($e->end_month === null || $e->end_month >= $m)) {
            throw new ActivityError('In quel mese la persona è già iscritta al corso: la prova non serve.');
        }
        $done = $this->dates($a->id, $personId);
        if (in_array($date, $done, true)) {
            throw new ActivityError('La prova di quel giorno è già registrata.');
        }
        // Assicurazione: chi non è socio quel giorno non è coperto. La presa visione è della persona o di chi ne è responsabile.
        $member = $this->members->isActive($personId, $date);
        if (! $member && ! $insuranceAck) {
            throw new ActivityError(self::INSURANCE.' Conferma che la persona, o chi ne è responsabile, ne ha preso visione.');
        }
        $this->connection()->table('app.trials')->insert([
            'org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(), 'activity_id' => $a->id, 'person_id' => $personId,
            'trial_date' => $date, 'created_by' => $userId,
            'insurance_ack_at' => $member ? null : now(), 'insurance_ack_by' => $member ? null : $userId,
        ]);
        $this->audit->record('trial.added', 'app.activities', $a->id, ['person_id' => $personId, 'date' => $date, 'insurance_ack' => ! $member]);

        return count($done) >= $a->trial_days ? 'Attenzione: ha già fatto '.self::daysText($done).' e il corso ne prevede '.$a->trial_days.'.' : '';
    }

    /** Toglie un giorno di prova registrato per errore; non se il primo mese dell'iscrizione si paga da quel giorno. */
    public function remove(string $trialId, string $activityId): void
    {
        $t = $this->connection()->table('app.trials')->where('id', $trialId)->where('activity_id', $activityId)->first(['person_id', 'trial_date']);
        if ($t === null || ! is_string($t->person_id ?? null) || ! is_string($t->trial_date ?? null)) {
            throw new ActivityError('Prova non trovata.');
        }
        if (Enrollment::query()->where('activity_id', $activityId)->where('person_id', $t->person_id)->where('trial_from', $t->trial_date)->exists()) {
            throw new ActivityError('La persona si è iscritta e paga da questo giorno: la prova non si può togliere.');
        }
        $this->connection()->table('app.trials')->where('id', $trialId)->delete();
        $this->audit->record('trial.removed', 'app.activities', $activityId, ['person_id' => $t->person_id, 'date' => $t->trial_date]);
    }

    /** @return list<string> le prove di una persona a un corso, dalla prima */
    public function dates(string $activityId, string $personId): array
    {
        return array_values(array_filter($this->connection()->table('app.trials')->where('activity_id', $activityId)->where('person_id', $personId)
            ->orderBy('trial_date')->pluck('trial_date')->all(), is_string(...)));
    }

    /**
     * Le prove di un corso, dalla più recente, con la persona e se si è iscritta.
     *
     * @return list<array{id: string, date: string, person_id: string, name: string, insurance_ack: bool, enrolled: bool}>
     */
    public function ofActivity(string $activityId): array
    {
        $rows = $this->connection()->table('app.trials as t')->join('app.people as p', 'p.id', '=', 't.person_id')
            ->leftJoin('app.enrollments as e', static fn (JoinClause $j): JoinClause => $j->on('e.activity_id', '=', 't.activity_id')->on('e.person_id', '=', 't.person_id'))
            ->where('t.activity_id', $activityId)->whereNull('p.deleted_at')->orderByDesc('t.trial_date')->orderByDesc('t.created_at')
            ->get(['t.id', 't.trial_date', 't.person_id', 't.insurance_ack_at', 'p.first_name', 'p.last_name', 'e.id as enrollment_id']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => self::str($r->id ?? null), 'date' => self::str($r->trial_date ?? null), 'person_id' => self::str($r->person_id ?? null),
                'name' => trim(self::str($r->last_name ?? null).' '.self::str($r->first_name ?? null)),
                'insurance_ack' => ($r->insurance_ack_at ?? null) !== null, 'enrolled' => ($r->enrollment_id ?? null) !== null,
            ];
        }

        return $out;
    }

    /**
     * Chi ha fatto una prova da $since e non è iscritto a quel corso (per la Bacheca), al massimo 200.
     *
     * @return list<array{activity_id: string, activity_name: string, person_id: string, name: string, last_date: string, count: int}>
     */
    public function notEnrolled(string $since): array
    {
        $rows = $this->connection()->table('app.trials as t')->join('app.activities as a', 'a.id', '=', 't.activity_id')
            ->join('app.people as p', 'p.id', '=', 't.person_id')
            ->leftJoin('app.enrollments as e', static fn (JoinClause $j): JoinClause => $j->on('e.activity_id', '=', 't.activity_id')->on('e.person_id', '=', 't.person_id'))
            ->whereNull('e.id')->whereNull('a.archived_at')->whereNull('p.deleted_at')->where('t.trial_date', '>=', $since)
            ->groupBy('t.activity_id', 't.person_id', 'a.name', 'p.first_name', 'p.last_name')
            ->orderByRaw('max(t.trial_date) desc')->limit(200)
            ->selectRaw('t.activity_id, t.person_id, a.name as activity_name, p.first_name, p.last_name, max(t.trial_date) as last_date, count(*) as n')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'activity_id' => self::str($r->activity_id ?? null), 'activity_name' => self::str($r->activity_name ?? null), 'person_id' => self::str($r->person_id ?? null),
                'name' => trim(self::str($r->last_name ?? null).' '.self::str($r->first_name ?? null)), 'last_date' => self::str($r->last_date ?? null),
                'count' => is_numeric($r->n ?? null) ? (int) $r->n : 0,
            ];
        }

        return $out;
    }

    /** Le prove già fatte, in parole, per chi iscrive ('' se nessuna). */
    public function note(string $activityId, string $personId): string
    {
        $done = $this->dates($activityId, $personId);

        return $done === [] ? '' : 'Ha già fatto '.self::daysText($done).'.';
    }

    /** Chi si iscrive a mese iniziato paga in proporzione? Solo rinnovo mensile dei corsi, e solo se il corso lo prevede. */
    public static function shares(Activity $a): bool
    {
        return $a->kind === ActivityKind::Course && $a->billing === Billing::Monthly && $a->first_month !== 'full';
    }

    /**
     * Da quale giorno si paga chi si iscrive da $startMonth: la prima prova fatta nel mese, altrimenti $from (se nel mese) o
     * il giorno dell'iscrizione se il mese è quello in corso. Vuoti = mese intero.
     *
     * @return Fields
     */
    public function enrollmentFields(Activity $a, string $personId, string $startMonth, ?string $from = null): array
    {
        $none = ['trial_from' => null, 'trial_left' => null, 'trial_total' => null];
        if (! self::shares($a)) {
            return $none;
        }
        $today = now()->toDateString();
        foreach ($this->dates($a->id, $personId) as $d) {
            if (substr($d, 0, 7) === $startMonth && $d <= $today) {
                [$left, $total] = self::ratio($a, $d);

                return $total < 1 ? $none : ['trial_from' => $d, 'trial_left' => max(1, $left), 'trial_total' => $total];
            }
        }
        $day = $from !== null && substr($from, 0, 7) === $startMonth ? $from : (substr($today, 0, 7) === $startMonth ? $today : '');
        if ($day === '') {
            return $none;
        }
        [$left, $total] = self::ratio($a, $day);

        return $total < 1 || $left >= $total ? $none : ['trial_from' => $day, 'trial_left' => $left, 'trial_total' => $total];
    }

    /**
     * La proporzione di chi ha già versato qualcosa per quel mese (per esempio un'iscrizione chiusa e riattivata): se il dovuto
     * scendesse sotto il versato si torna indietro fino al giorno che lo copre, o al mese intero. Così non restano soldi in più
     * non segnati (dal plugin, Trials::at_least_paid).
     *
     * @param  Fields  $fields
     * @return Fields
     */
    public static function atLeastPaid(Activity $a, array $fields, int $fee, int $paid): array
    {
        if ($fields['trial_from'] === null || $paid <= 0 || PaymentCalc::share($fee, (int) $fields['trial_left'], (int) $fields['trial_total']) >= $paid) {
            return $fields;
        }
        $first = substr($fields['trial_from'], 0, 7).'-01';
        for ($d = new DateTimeImmutable($fields['trial_from']); $d->format('Y-m-d') >= $first; $d = $d->modify('-1 day')) {
            [$left, $total] = self::ratio($a, $d->format('Y-m-d'));
            if ($total < 1 || $left >= $total) {
                break;
            }
            if (PaymentCalc::share($fee, $left, $total) >= $paid) {
                return ['trial_from' => $d->format('Y-m-d'), 'trial_left' => $left, 'trial_total' => $total];
            }
        }

        return ['trial_from' => null, 'trial_left' => null, 'trial_total' => null];
    }

    /**
     * La quota del mese pagato in proporzione, se l'iscrizione ne ha uno.
     *
     * @return array{month: string, due: int}|null
     */
    public static function firstMonth(Activity $a, Enrollment $e, int $fee): ?array
    {
        if ($e->trial_from === null || $e->trial_total === null || $e->trial_total < 1 || $a->billing !== Billing::Monthly) {
            return null;
        }
        $month = substr($e->trial_from, 0, 7);

        return $month < $e->start_month ? null : ['month' => $month, 'due' => PaymentCalc::share($fee, (int) $e->trial_left, $e->trial_total)];
    }

    /**
     * Lezioni del mese dal giorno indicato compreso, e lezioni di tutto il mese. Senza giorni delle lezioni: giorni del mese.
     *
     * @return array{0: int, 1: int}
     */
    public static function ratio(Activity $a, string $date): array
    {
        $first = substr($date, 0, 7).'-01';
        $last = (new DateTimeImmutable($first))->format('Y-m-t');
        if ($a->weekdays === []) {
            $total = (int) substr($last, 8, 2);

            return [$total - (int) substr($date, 8, 2) + 1, $total];
        }
        $all = self::courseDates($a, $first, $last);

        return [count(array_filter($all, static fn (string $d): bool => $d >= $date)), count($all)];
    }

    /**
     * Le date delle lezioni tra $from e $to: i giorni della settimana del corso, dentro inizio e fine del corso.
     *
     * @return list<string>
     */
    public static function courseDates(Activity $a, string $from, string $to): array
    {
        $start = $a->starts_on?->format('Y-m-d');
        $end = $a->ends_on?->format('Y-m-d');
        $out = [];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $s = $d->format('Y-m-d');
            if (in_array((int) $d->format('N'), $a->weekdays, true) && ($start === null || $s >= $start) && ($end === null || $s <= $end)) {
                $out[] = $s;
            }
        }

        return $out;
    }

    /**
     * «la prova il 20/11/2026», «la prova il 20/11/2026 e il 27/11/2026».
     *
     * @param  list<string>  $dates
     */
    public static function daysText(array $dates): string
    {
        $d = array_map(static fn (string $x): string => 'il '.date('d/m/Y', (int) strtotime($x)), $dates);
        $lastOne = array_pop($d);

        return 'la prova '.($d === [] ? (string) $lastOne : implode(', ', $d).' e '.$lastOne);
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
