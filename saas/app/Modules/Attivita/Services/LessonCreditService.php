<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Crediti\Contracts\CoinCoverage;
use App\Modules\Soci\Contracts\MemberType;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Importi a favore dei corsi a lezioni (dal plugin, CourseCredits, passo C5). Una lezione annullata in un mese già fissato
 * toglie la lezione dal dovuto di ogni iscritto per cui contava; chi aveva già pagato ha la differenza a favore, che si
 * scala dal rinnovo dello stesso corso (mai su un altro), si restituisce in denaro o diventa un recupero (allora la lezione
 * resta dovuta). Nessuna scrittura in prima nota alla nascita né allo scalo: solo la restituzione è un'uscita.
 *
 * @phpstan-type Credit array{id: string, activity_id: string, person_id: string, month: string, lesson_date: string, cents: int, status: string, makeup_date: string|null, refunded_cents: int, expired_cents: int, expires_on: string, used: int, closed: bool}
 */
final readonly class LessonCreditService
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ActivityService $activities,
        private CourseMonths $months,
        private SessionService $sessions,
        private Ledger $ledger,
        private CoinCoverage $coins,
        private AuditLog $audit,
    ) {}

    /**
     * Dopo un cambio della lezione del $date: se è annullata in un mese fissato nascono le righe (e l'email a chi aveva
     * pagato); se è stata rimessa, spostata o tenuta, le righe aperte e mai usate di quella data si tolgono.
     */
    public function sync(Activity $a, string $date): void
    {
        if (! CourseMonths::applies($a)) {
            return;
        }
        $month = substr($date, 0, 7);
        $cancelled = LessonException::query()->where('activity_id', $a->id)->where('lesson_date', $date)->where('action', 'cancel')->exists();
        if (! $cancelled) {
            foreach ($this->connection()->table('app.lesson_credits')->where('activity_id', $a->id)->where('lesson_date', $date)->whereNull('closed_at')
                ->where('refunded_cents', 0)->pluck('id') as $id) {
                if (! $this->connection()->table('app.lesson_credit_uses')->where('credit_id', $id)->exists()) {
                    $this->connection()->table('app.lesson_credits')->where('id', $id)->delete();
                }
            }

            return;
        }
        $fixed = $this->months->fixed($a, $month);
        if ($fixed === null || ! in_array($date, $fixed, true)) {
            return; // mese non fissato: la lezione esce da sola dal conteggio, senza righe
        }
        $paid = $this->ledger->activityPayments($a->id);
        $coins = $this->coins->coveredCents($a->id);
        foreach ($this->connection()->table('app.course_month_dues')->where('activity_id', $a->id)->where('month', $month)->where('price_cents', '>', 0)->get(['person_id', 'price_cents']) as $d) {
            $v = get_object_vars($d);
            $personId = is_string($v['person_id'] ?? null) ? $v['person_id'] : '';
            $price = is_numeric($v['price_cents'] ?? null) ? (int) $v['price_cents'] : 0;
            $e = Enrollment::query()->where('activity_id', $a->id)->where('person_id', $personId)->first();
            if ($e === null || ($e->trial_from !== null && substr($e->trial_from, 0, 10) > $date && substr($e->trial_from, 0, 7) === $month)) {
                continue; // per questa persona la lezione non contava
            }
            if (isset($coins[$personId][$month])) {
                continue; // mese pagato nella moneta interna: la restituzione è in moneta (passo C7)
            }
            $inserted = $this->connection()->table('app.lesson_credits')->insertOrIgnore([
                'org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(), 'activity_id' => $a->id, 'person_id' => $personId,
                'month' => $month, 'lesson_date' => $date, 'cents' => $price, 'expires_on' => $this->expiresOn($personId, $date),
            ]);
            if ($inserted === 1 && ($paid[$personId][$month] ?? 0) > 0) {
                $this->mailCancelled($a, $personId, $date, $month);
            }
        }
    }

    /** Una lezione con un importo già scalato o restituito non si rimette e non si sposta più. */
    public function assertChangeable(Activity $a, string $date): void
    {
        foreach ($this->credits($a->id) as $c) {
            if ($c['lesson_date'] === $date && ($c['used'] > 0 || $c['refunded_cents'] > 0)) {
                throw new ActivityError('L\'importo a favore di questa lezione è già stato scalato da un rinnovo: la lezione resta annullata. Per un recupero, segnalo sulla persona.');
            }
        }
    }

    /** Quanto tolgono dal dovuto del mese le lezioni annullate (le righe aperte, non i recuperi). */
    public function reduction(string $activityId, string $personId, string $month): int
    {
        $sum = $this->connection()->table('app.lesson_credits')->where('activity_id', $activityId)->where('person_id', $personId)->where('month', $month)
            ->where('status', 'open')->selectRaw('coalesce(sum(cents - expired_cents), 0) AS s')->value('s');

        return is_numeric($sum) ? (int) $sum : 0;
    }

    /**
     * Gli scali di un corso: per persona, quanto spostano dal mese della lezione al mese di rinnovo.
     *
     * @return list<array{person_id: string, from: string, to: string, cents: int}>
     */
    public function uses(string $activityId): array
    {
        $out = [];
        foreach ($this->connection()->table('app.lesson_credit_uses as u')->join('app.lesson_credits as c', 'c.id', '=', 'u.credit_id')
            ->where('c.activity_id', $activityId)->get(['c.person_id', 'c.month as from_month', 'u.month as to_month', 'u.cents']) as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): string => is_string($v[$k] ?? null) ? $v[$k] : '';
            $out[] = ['person_id' => $s('person_id'), 'from' => $s('from_month'), 'to' => $s('to_month'),
                'cents' => is_numeric($v['cents'] ?? null) ? (int) $v['cents'] : 0];
        }

        return $out;
    }

    /**
     * Scalo dal rinnovo (dentro l'incasso, prima del controllo del dovuto): l'importo a favore dei mesi precedenti copre il
     * mese $month dello stesso corso, fino alla scadenza dell'importo. Restituisce i centesimi scalati.
     */
    public function applyToMonth(Activity $a, string $personId, string $month): int
    {
        if (! CourseMonths::applies($a)) {
            return 0;
        }
        $row = null;
        foreach ($this->activities->status($a) as $s) {
            if ($s['person_id'] === $personId) {
                $row = $s;
            }
        }
        if ($row === null) {
            return 0;
        }
        $byMonth = [];
        foreach ($row['summary']['months'] as $m) {
            $byMonth[$m['month']] = $m;
        }
        $left = $byMonth[$month]['missing'] ?? 0;
        if ($left <= 0) {
            return 0;
        }
        $today = now('Europe/Rome')->toDateString();
        $used = 0;
        foreach ($this->credits($a->id, $personId) as $c) {
            if ($left <= 0) {
                break;
            }
            if ($c['closed'] || $c['status'] !== 'open' || $c['month'] >= $month || $c['expires_on'] < $today || $month > substr($c['expires_on'], 0, 7)) {
                continue;
            }
            $origin = $byMonth[$c['month']] ?? null;
            $over = $origin === null ? 0 : max(0, $origin['paid'] - ($origin['due'] ?? 0));
            $avail = min($c['cents'] - $c['refunded_cents'] - $c['expired_cents'] - $c['used'], $over);
            $take = min($avail, $left);
            if ($take <= 0) {
                continue;
            }
            $this->connection()->table('app.lesson_credit_uses')->insert(['org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(),
                'credit_id' => $c['id'], 'month' => $month, 'cents' => $take]);
            $this->audit->record('course.credit_used', 'app.activities', $a->id, ['person_id' => $personId, 'month' => $month, 'cents' => $take]);
            $left -= $take;
            $used += $take;
            // Il versato del mese della lezione scende: chi viene dopo non riprende la stessa somma.
            $byMonth[$c['month']]['paid'] = ($byMonth[$c['month']]['paid'] ?? 0) - $take;
        }

        return $used;
    }

    /**
     * Le righe di una persona (o di tutto il corso), dalla lezione più recente.
     *
     * @return list<Credit>
     */
    public function credits(string $activityId, ?string $personId = null): array
    {
        $q = $this->connection()->table('app.lesson_credits')->where('activity_id', $activityId);
        if ($personId !== null) {
            $q->where('person_id', $personId);
        }
        $usedBy = [];
        foreach ($this->connection()->table('app.lesson_credit_uses')->whereIn('credit_id', (clone $q)->pluck('id'))->get(['credit_id', 'cents']) as $u) {
            $uv = get_object_vars($u);
            $k = is_string($uv['credit_id'] ?? null) ? $uv['credit_id'] : '';
            $usedBy[$k] = ($usedBy[$k] ?? 0) + (is_numeric($uv['cents'] ?? null) ? (int) $uv['cents'] : 0);
        }
        $out = [];
        foreach ($q->orderByDesc('lesson_date')->get() as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): string => is_string($v[$k] ?? null) ? $v[$k] : '';
            $i = static fn (string $k): int => is_numeric($v[$k] ?? null) ? (int) $v[$k] : 0;
            $out[] = ['id' => $s('id'), 'activity_id' => $s('activity_id'), 'person_id' => $s('person_id'), 'month' => $s('month'), 'lesson_date' => substr($s('lesson_date'), 0, 10),
                'cents' => $i('cents'), 'status' => $s('status'), 'makeup_date' => $s('makeup_date') !== '' ? substr($s('makeup_date'), 0, 10) : null,
                'refunded_cents' => $i('refunded_cents'), 'expired_cents' => $i('expired_cents'), 'expires_on' => substr($s('expires_on'), 0, 10),
                'used' => $usedBy[$s('id')] ?? 0, 'closed' => $s('closed_at') !== ''];
        }

        return $out;
    }

    /**
     * Quanto resta a favore di una riga: la sua quota, meno scalato, restituito e scaduto, e non oltre il versato in più del mese.
     *
     * @param  Credit  $c
     */
    public function available(Activity $a, array $c): int
    {
        if ($c['closed'] || $c['status'] !== 'open') {
            return 0;
        }
        foreach ($this->activities->status($a) as $s) {
            if ($s['person_id'] !== $c['person_id']) {
                continue;
            }
            foreach ($s['summary']['months'] as $m) {
                if ($m['month'] === $c['month']) {
                    return max(0, min($c['cents'] - $c['refunded_cents'] - $c['expired_cents'] - $c['used'], $m['paid'] - $m['due']));
                }
            }
        }

        return 0;
    }

    /** Recupero concordato: la lezione resta dovuta e l'importo a favore non c'è più. */
    public function setMakeup(string $activityId, string $creditId, string $date): void
    {
        $a = $this->activities->find($activityId);
        $c = $this->find($a, $creditId);
        if ($c['used'] > 0 || $c['refunded_cents'] > 0 || $c['closed']) {
            throw new ActivityError('L\'importo di questa lezione è già stato scalato, restituito o chiuso: il recupero non si segna più.');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || LessonCalendar::dates($a, null, null, $date, $date) === []) {
            throw new ActivityError('Il recupero va in un giorno in cui il corso ha lezione.');
        }
        $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->update(['status' => 'makeup', 'makeup_date' => $date]);
        $this->audit->record('course.credit_makeup', 'app.activities', $a->id, ['date' => $c['lesson_date'], 'makeup' => $date]);
    }

    public function clearMakeup(string $activityId, string $creditId): void
    {
        $a = $this->activities->find($activityId);
        $c = $this->find($a, $creditId);
        $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->update(['status' => 'open', 'makeup_date' => null]);
        $this->audit->record('course.credit_makeup', 'app.activities', $a->id, ['date' => $c['lesson_date'], 'makeup' => null]);
    }

    /** Restituzione in denaro: uscita in prima nota («Restituzione quote») e riga segnata, nella stessa transazione. */
    public function refund(string $activityId, string $creditId, string $accountId, string $date, ?string $method): int
    {
        $a = $this->activities->find($activityId);
        $c = $this->find($a, $creditId);
        $cents = $this->available($a, $c);
        if ($cents <= 0) {
            throw new ActivityError('Non resta niente a favore per questa lezione.');
        }
        $category = $this->ledger->namedCategory('Restituzione quote', CategoryKind::ActivityCost);
        $name = $this->personName($c['person_id']);

        return $this->connection()->transaction(function () use ($a, $c, $cents, $accountId, $date, $method, $category, $name): int {
            $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->lockForUpdate()->value('id');
            try {
                $tx = $this->ledger->recordExpense(new Expense($date, $accountId, $category, $cents, $method !== null && $method !== '' ? PaymentMethod::from($method) : null,
                    mb_substr('Restituzione: lezione annullata del '.date('d/m/Y', (int) strtotime($c['lesson_date'])).' di '.$a->name.' ('.$name.')', 0, 255), $c['person_id'], null, null, $a->id));
            } catch (LedgerError $e) {
                throw new ActivityError($e->getMessage(), 0, $e);
            }
            $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->update(['refunded_cents' => $c['refunded_cents'] + $cents, 'refund_tx' => $tx]);
            $this->audit->record('course.credit_refunded', 'app.activities', $a->id, ['date' => $c['lesson_date'], 'cents' => $cents]);

            return $cents;
        });
    }

    /** @return Credit */
    private function find(Activity $a, string $creditId): array
    {
        foreach ($this->credits($a->id) as $c) {
            if ($c['id'] === $creditId) {
                return $c;
            }
        }

        throw new ActivityError('Lezione annullata non trovata.');
    }

    /**
     * La scadenza, fissata quando l'importo nasce (Q12): soci fino alla fine del primo mese dell'anno fiscale dopo quello
     * della lezione; chi non è socio fino all'ultimo giorno dell'anno fiscale della lezione (consulente, 27/11/2026).
     */
    private function expiresOn(string $personId, string $date): string
    {
        $row = $this->connection()->table('app.fiscal_years')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->first(['ends_on']);
        $ends = $row === null ? null : (get_object_vars($row)['ends_on'] ?? null);
        $end = is_string($ends) ? substr($ends, 0, 10) : substr($date, 0, 4).'-12-31';
        $type = $this->connection()->table('app.people')->where('id', $personId)->value('type');
        if (! is_string($type) || MemberType::tryFrom($type)?->isMember() !== true) {
            return $end;
        }

        return date('Y-m-t', (int) strtotime($end.' +1 day'));
    }

    private function mailCancelled(Activity $a, string $personId, string $date, string $month): void
    {
        try {
            $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'email']);
            $v = $p === null ? [] : get_object_vars($p);
            $email = is_string($v['email'] ?? null) ? $v['email'] : '';
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return;
            }
            $c = null;
            foreach ($this->credits($a->id, $personId) as $x) {
                if ($x['lesson_date'] === $date) {
                    $c = $x;
                }
            }
            $amount = $c === null ? 0 : $this->available($a, $c);
            if ($c === null || $amount <= 0) {
                return;
            }
            ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
            Notification::route('mail', $email)->notify(new GroupBookingNotification('Lezione annullata: '.$a->name, 'Ciao '.(is_string($v['first_name'] ?? null) ? $v['first_name'] : '').',', [
                'la lezione di «'.$a->name.'» del '.date('d/m/Y', (int) strtotime($date)).' è annullata. '.Money::format($amount).' restano a tuo favore e si scalano dal prossimo rinnovo del corso, oppure si può concordare con la segreteria il recupero della lezione o la restituzione. L\'importo vale fino al '.date('d/m/Y', (int) strtotime($c['expires_on'])).'.',
            ], $area, $org));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function personName(string $personId): string
    {
        $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'last_name']);
        $v = $p === null ? [] : get_object_vars($p);

        return trim((is_string($v['first_name'] ?? null) ? $v['first_name'] : '').' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : ''));
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
