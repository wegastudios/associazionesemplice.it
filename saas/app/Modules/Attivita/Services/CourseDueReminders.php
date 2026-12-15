<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Attivita\Jobs\SendActivityReminder;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\OrgTexts;
use App\Modules\Core\Contracts\ReminderKinds;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Promemoria della mensilità dei corsi non pagata (dal Reminders::dues del plugin): dopo l'ULTIMA lezione del mese si
 * ricorda a chi non ha ancora pagato il mese dopo (i corsi si rinnovano a inizio mese). Un solo promemoria per persona,
 * corso e mese (tabella app.reminders, tipo «dues»); non per i corsi una tantum o a trimestre, né oltre la fine dell'anno
 * delle attività o del corso. Corso senza giorni di lezione: dal 25 del mese. Corso a lezioni effettive: il mese dopo si
 * fissa al momento del promemoria e si chiede quell'importo, come il plugin. Vale con l'interruttore «course_dues» e la
 * spunta dei promemoria dell'ente; per un minore o un ospite senza email scrive al tutore o a chi l'ha portato.
 */
final readonly class CourseDueReminders
{
    public const KIND = 'dues';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private Features $features,
        private ActivityService $activities,
        private CourseMonths $months,
        private FruitionContext $fruition,
        private ActivityReminders $reminders,
        private SessionService $sessions,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->get(ActivityReminders::ENABLED, false) === true && ReminderKinds::on($this->settings, ReminderKinds::DUES) && $this->features->enabled(Feature::CourseDues);
    }

    /** Conta (e con $send manda) i promemoria di oggi. */
    public function run(string $today, bool $send = true): int
    {
        $current = substr($today, 0, 7);
        $target = self::nextMonth($current);
        $n = 0;
        $courses = Activity::query()->where('kind', ActivityKind::Course->value)->whereNull('archived_at')
            ->whereIn('billing', [Billing::Monthly->value, Billing::Lessons->value])->orderBy('name')->get();
        foreach ($courses as $a) {
            if (! $this->renews($a, $target) || ! $this->lastLessonPassed($a, $current, $today)) {
                continue;
            }
            if ($send && CourseMonths::applies($a)) {
                $this->months->fix($a, $target, 'reminder'); // a lezioni: il mese dopo si fissa adesso e si chiede quell'importo
            }
            foreach ($this->dues($a, $target) as $personId => $due) {
                if ($due['missing'] > 0 && $this->deliver($personId, $a->id.'|'.$target, $today, $send)) {
                    $n++;
                }
            }
        }

        return $n;
    }

    /** Il testo del promemoria al momento dell'invio, se la persona deve ancora qualcosa: oggetto e righe, con {who}. */
    public function send(string $personId, string $ref): void
    {
        [$activityId, $target] = array_pad(explode('|', $ref, 2), 2, '');
        $a = Activity::query()->whereKey($activityId)->whereNull('archived_at')->first();
        $to = $this->reminders->recipient($personId);
        if (! $a instanceof Activity || $to === null || ! $this->renews($a, $target)) {
            return;
        }
        $due = $this->dues($a, $target)[$personId] ?? null;
        if ($due === null || $due['missing'] <= 0) {
            return; // nel frattempo ha pagato, o non è più iscritto
        }
        $who = $to['about'] !== '' ? 'per '.$to['about'].' ' : '';
        $line = 'il corso «'.$a->name.'» si rinnova all\'inizio di '.self::monthName($target).': '.$who
            .($due['paid'] > 0 ? 'restano da pagare '.Money::format($due['missing']).' della mensilità' : 'la mensilità è di '.Money::format($due['missing'])).'.';
        ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
        Notification::route('mail', $to['email'])->notifyNow(new GroupBookingNotification(OrgTexts::say('Rinnovo del corso {attivita}', ['attivita' => $a->name]), 'Ciao '.$to['first_name'].',', [
            $line,
            OrgTexts::say('Puoi pagare in segreteria o, dove previsto, online dall\'area soci.'),
            OrgTexts::say('Se non vuoi più frequentare, avvisa la segreteria prima dell\'inizio del mese. Se hai già pagato, ignora questo messaggio.'),
        ], $area, $org));
    }

    /**
     * Quanto deve e quanto ha già pagato per il mese ogni iscritto che a quel mese è ancora iscritto (non sospeso).
     *
     * @return array<string, array{due: int, paid: int, missing: int}>
     */
    private function dues(Activity $a, string $target): array
    {
        $enrollments = Enrollment::query()->where('activity_id', $a->id)->whereNull('end_month')->whereNull('cancelled_at')
            ->where('start_month', '<=', $target)->get()->keyBy('person_id');
        if ($enrollments->isEmpty()) {
            return [];
        }
        $suspended = array_flip(array_values(array_filter($this->connection()->table('app.people')->whereIn('id', $enrollments->keys()->all())->whereNotNull('suspended_at')->pluck('id')->all(), 'is_string')));
        $out = [];
        foreach ($this->activities->status($a) as $row) {
            $e = $enrollments->get($row['person_id']);
            if (! $e instanceof Enrollment || isset($suspended[$row['person_id']])) {
                continue;
            }
            $fee = $row['fee'];
            if (CourseMonths::applies($a)) {
                $fee = max(0, $this->months->due($a, $e, $target, $fee)['due'] - app(LessonCreditService::class)->reduction($a->id, $e->person_id, $target));
            } else {
                $first = TrialService::firstMonth($a, $e, $fee);
                $fee = $first !== null && $first['month'] === $target ? $first['due'] : $fee;
            }
            $paid = 0;
            foreach ($row['summary']['months'] as $m) {
                if ($m['month'] === $target) {
                    $paid = $m['paid'];
                }
            }
            if ($fee > 0) {
                $out[$row['person_id']] = ['due' => $fee, 'paid' => $paid, 'missing' => max(0, $fee - $paid)];
            }
        }

        return $out;
    }

    /** Il corso si rinnova quel mese: a mesi o a lezioni, il mese è nel suo anno delle attività e il corso non è finito prima. */
    private function renews(Activity $a, string $target): bool
    {
        if ($a->kind !== ActivityKind::Course || ! in_array($a->billing, [Billing::Monthly, Billing::Lessons], true)) {
            return false;
        }
        if ($a->billing === Billing::Lessons && ! CourseMonths::applies($a)) {
            return false;
        }
        if (! in_array($target, $this->activities->year($a)['months'], true)) {
            return false; // il mese dopo è nell'anno delle attività successivo
        }

        return $a->ends_on === null || $a->ends_on->format('Y-m') >= $target;
    }

    /** L'ultima lezione del mese c'è già stata; senza giorni di lezione vale dal 25 del mese. */
    private function lastLessonPassed(Activity $a, string $month, string $today): bool
    {
        if ($a->weekdays === []) {
            return $today > $month.'-24';
        }
        $dates = $this->fruition->monthDates($a, $month);

        return $dates !== [] && $today > max($dates);
    }

    private function deliver(string $personId, string $ref, string $today, bool $send): bool
    {
        $c = $this->connection();
        if ($this->reminders->recipient($personId) === null || $c->table('app.reminders')->where('person_id', $personId)->where('kind', self::KIND)->where('ref', $ref)->exists()) {
            return false;
        }
        if (! $send) {
            return true;
        }
        // Prima si prenota l'invio (chiave unica): due giri in parallelo non mandano due email.
        if ($c->table('app.reminders')->insertOrIgnore(['org_id' => $this->context->require()->id, 'person_id' => $personId, 'kind' => self::KIND, 'ref' => $ref]) === 0) {
            return false;
        }
        try {
            SendActivityReminder::dispatch($this->context->require()->id, $personId, self::KIND, $ref, $today);
        } catch (Throwable $e) {
            $this->reminders->releaseClaim($personId, self::KIND, $ref);
            report($e);

            return false;
        }

        return true;
    }

    private static function nextMonth(string $month): string
    {
        return date('Y-m', (int) strtotime($month.'-01 12:00:00 UTC +1 month'));
    }

    private static function monthName(string $month): string
    {
        return mb_strtolower(ActivityService::monthLabel($month));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
