<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\LessonException;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Crediti\Contracts\CoinCoverage;
use App\Modules\Crediti\Contracts\LessonCancelledCoins;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PersonDeleted;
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
        private LessonCancelledCoins $lessonCoins,
        private AuditLog $audit,
    ) {}

    /**
     * Dopo un cambio della lezione del $date: se è annullata in un mese fissato nascono le righe e un'email a ogni iscritto
     * per cui la lezione contava (Q4: anche a chi non ha ancora pagato); se è stata rimessa, spostata o tenuta, le righe aperte e mai usate di quella data si tolgono.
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
                if (is_string($id) && ! $this->connection()->table('app.lesson_credit_uses')->where('credit_id', $id)->exists()) {
                    app(LessonFunds::class)->putBack($id, $a->id, PHP_INT_MAX, 'Lezione rimessa in calendario');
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
            if (isset($coins[$personId][$month]) && ! $this->connection()->table('app.lesson_credits')->where('activity_id', $a->id)->where('person_id', $personId)->where('lesson_date', $date)->exists()) {
                // Mese pagato nella moneta interna (C7): con la restituzione in moneta accesa torna la quota in moneta e la riga
                // nasce già chiusa (toglie la lezione dal dovuto, la lezione non si rimette più); spenta, importo a favore in euro.
                $note = $this->lessonCoins->lessonCancelled($a->id, $personId, $month, $price, $date);
                if ($note !== null) {
                    $this->connection()->table('app.lesson_credits')->insert([
                        'org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(), 'activity_id' => $a->id, 'person_id' => $personId,
                        'month' => $month, 'lesson_date' => $date, 'cents' => $price, 'refunded_cents' => $price, 'expires_on' => $this->expiresOn($personId, $date),
                        'closed_at' => now(), 'note' => $note,
                    ]);

                    continue;
                }
            }
            $creditId = Str::uuid7()->toString();
            $inserted = $this->connection()->table('app.lesson_credits')->insertOrIgnore([
                'org_id' => $this->context->require()->id, 'id' => $creditId, 'activity_id' => $a->id, 'person_id' => $personId,
                'month' => $month, 'lesson_date' => $date, 'cents' => $price, 'expires_on' => $this->expiresOn($personId, $date),
            ]);
            if ($inserted === 1 && ($paid[$personId][$month] ?? 0) > 0) {
                app(LessonFunds::class)->takeForCredit($creditId, $a->id, $personId, $month, $price); // quota del referente (E5)
            }
            if ($inserted === 1) {
                $this->mailCancelled($a, $personId, $date, ($paid[$personId][$month] ?? 0) > 0 || isset($coins[$personId][$month]), $price);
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

    /**
     * Il dovuto del mese fissato si fotografa per una persona dopo che una lezione era già stata annullata (la fotografia
     * nasce alla prima lettura o al primo incasso di quella persona): nascono le stesse righe che `sync` crea per gli altri,
     * così la lezione esce dal dovuto e «Ripristina» la rimette. Nessuna email e nessuna quota del fondo: non ha ancora pagato.
     *
     * @param  list<string>  $dates
     */
    public function lateCancelled(Activity $a, string $personId, string $month, int $price, array $dates): void
    {
        foreach ($dates as $date) {
            $this->connection()->table('app.lesson_credits')->insertOrIgnore([
                'org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(), 'activity_id' => $a->id, 'person_id' => $personId,
                'month' => $month, 'lesson_date' => $date, 'cents' => $price, 'expires_on' => $this->expiresOn($personId, $date),
            ]);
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
            // La quota ripresa per la lezione torna nel fondo in proporzione a quanto si scala (il rinnovo ne accantona meno).
            $base = $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->value('fund_base');
            app(LessonFunds::class)->putBack($c['id'], $a->id, (int) round((is_numeric($base) ? (int) $base : 0) * $take / max(1, $c['cents'])), 'Lezione annullata scalata dal rinnovo');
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
     * @param  bool  $withDeleted  anche se la persona è già eliminata (rete di sicurezza notturna)
     */
    public function available(Activity $a, array $c, bool $withDeleted = false): int
    {
        if ($c['closed'] || $c['status'] !== 'open') {
            return 0;
        }
        foreach ($this->activities->status($a, $withDeleted) as $s) {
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
        app(LessonFunds::class)->putBack($c['id'], $a->id, PHP_INT_MAX, 'Lezione recuperata');
        $this->audit->record('course.credit_makeup', 'app.activities', $a->id, ['date' => $c['lesson_date'], 'makeup' => $date]);
    }

    public function clearMakeup(string $activityId, string $creditId): void
    {
        $a = $this->activities->find($activityId);
        $c = $this->find($a, $creditId);
        $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->update(['status' => 'open', 'makeup_date' => null]);
        app(LessonFunds::class)->takeAgain($c['id']);
        $this->audit->record('course.credit_makeup', 'app.activities', $a->id, ['date' => $c['lesson_date'], 'makeup' => null]);
    }

    /**
     * Restituzione in denaro: storno dell'entrata in prima nota (sulla voce dell'ultimo incasso della persona per il corso,
     * nel mese della lezione o in generale) e riga segnata, nella stessa transazione.
     */
    public function refund(string $activityId, string $creditId, string $accountId, string $date, ?string $method): int
    {
        $a = $this->activities->find($activityId);
        $c = $this->find($a, $creditId);
        $cents = $this->available($a, $c);
        if ($cents <= 0) {
            throw new ActivityError('Non resta niente a favore per questa lezione.');
        }
        $category = $this->ledger->reversalCategoryFor($a->id, $c['person_id'], substr($c['lesson_date'], 0, 7));
        $name = $this->personName($c['person_id']);

        return $this->connection()->transaction(function () use ($a, $c, $cents, $accountId, $date, $method, $category, $name): int {
            $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->lockForUpdate()->value('id');
            try {
                $tx = $this->ledger->recordExpense(new Expense($date, $accountId, $category, $cents, $method !== null && $method !== '' ? PaymentMethod::from($method) : null,
                    mb_substr('Storno: lezione annullata del '.date('d/m/Y', (int) strtotime($c['lesson_date'])).' di '.$a->name.' ('.$name.')', 0, 255), $c['person_id'], null, null, $a->id, reversal: true));
            } catch (LedgerError $e) {
                throw new ActivityError($e->getMessage(), 0, $e);
            }
            $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->update(['refunded_cents' => $c['refunded_cents'] + $cents, 'refund_tx' => $tx]);
            $this->audit->record('course.credit_refunded', 'app.activities', $a->id, ['date' => $c['lesson_date'], 'cents' => $cents]);

            return $cents;
        });
    }

    /**
     * Gli importi a favore scaduti e ancora aperti, di tutti i corsi (anche di anni già chiusi), con quanto resta.
     *
     * @return list<array{id: string, activity_id: string, label: string, person_id: string, cents: int}>
     */
    public function expiredOpen(): array
    {
        $today = now('Europe/Rome')->toDateString();
        $out = [];
        foreach ($this->connection()->table('app.lesson_credits as c')->join('app.activities as a', 'a.id', '=', 'c.activity_id')->join('app.people as p', 'p.id', '=', 'c.person_id')
            ->whereNull('c.closed_at')->where('c.status', 'open')->where('c.expires_on', '<', $today)->orderBy('c.lesson_date')
            ->get(['c.id', 'c.activity_id', 'c.person_id', 'c.lesson_date', 'a.name', 'p.first_name', 'p.last_name']) as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): string => is_string($v[$k] ?? null) ? $v[$k] : '';
            $a = Activity::query()->find($s('activity_id'));
            if (! $a instanceof Activity) {
                continue;
            }
            $c = null;
            foreach ($this->credits($a->id, $s('person_id')) as $x) {
                if ($x['id'] === $s('id')) {
                    $c = $x;
                }
            }
            $left = $c === null ? 0 : $this->available($a, $c);
            if ($left <= 0) {
                continue; // nessun versamento in più: la lezione è solo uscita dal dovuto, non c'è niente da chiudere
            }
            $out[] = ['id' => $s('id'), 'activity_id' => $a->id, 'person_id' => $s('person_id'), 'cents' => $left,
                'label' => trim($s('first_name').' '.$s('last_name')).' · '.$s('name').' · lezione del '.date('d/m/Y', (int) strtotime($s('lesson_date'))).' · '.Money::format($left)];
        }

        return $out;
    }

    /**
     * Gli importi ancora aperti (non chiusi, con qualcosa a favore) delle lezioni fino a $until: per la chiusura dell'anno.
     *
     * @return list<array{credit_id: string, activity_id: string, person_id: string, lesson_date: string, cents: int, expires_on: string, member: bool}>
     */
    public function openUntil(string $until): array
    {
        $out = [];
        foreach ($this->connection()->table('app.lesson_credits')->whereNull('closed_at')->where('status', 'open')->where('lesson_date', '<=', $until)
            ->distinct()->pluck('activity_id') as $id) {
            $a = Activity::query()->find(is_string($id) ? $id : '');
            if (! $a instanceof Activity) {
                continue;
            }
            foreach ($this->credits($a->id) as $c) {
                $left = $c['closed'] || $c['status'] !== 'open' || $c['lesson_date'] > $until ? 0 : $this->available($a, $c);
                if ($left > 0) {
                    $type = $this->connection()->table('app.people')->where('id', $c['person_id'])->value('type');
                    $out[] = ['credit_id' => $c['id'], 'activity_id' => $a->id, 'person_id' => $c['person_id'], 'lesson_date' => $c['lesson_date'], 'cents' => $left,
                        'expires_on' => $c['expires_on'], 'member' => is_string($type) && MemberType::tryFrom($type)?->isMember() === true];
                }
            }
        }

        return $out;
    }

    /**
     * Chiude gli importi scaduti: restano all'associazione come contributo per le attività. Nessuna scrittura in prima nota
     * (l'incasso c'era già): si segna solo quanto è scaduto. Restituisce [righe, centesimi].
     *
     * @return array{0: int, 1: int}
     */
    public function closeExpired(?string $userId): array
    {
        $n = 0;
        $total = 0;
        foreach ($this->expiredOpen() as $r) {
            $this->connection()->table('app.lesson_credits')->where('id', $r['id'])->whereNull('closed_at')->increment('expired_cents', $r['cents'], [
                'closed_at' => now(), 'closed_by' => $userId, 'note' => 'scaduto: contributo per le attività dell\'associazione',
            ]);
            $this->audit->record('course.credit_expired', 'app.activities', $r['activity_id'], ['cents' => $r['cents']]);
            $n++;
            $total += $r['cents'];
        }

        return [$n, $total];
    }

    /**
     * Persona eliminata (dal plugin, CourseCredits::anonymized): quello che ha ancora a favore si chiude come scaduto, con
     * la nota «dati della persona cancellati». Nessuna scrittura in prima nota (l'incasso c'era già). Vale anche per chi era
     * già eliminato e passa dalla rete di sicurezza notturna: la situazione del corso si legge anche per le persone eliminate.
     */
    public function onPersonDeleted(PersonDeleted $event): void
    {
        foreach ($this->connection()->table('app.lesson_credits')->where('person_id', $event->personId)->whereNull('closed_at')->where('status', 'open')
            ->distinct()->pluck('activity_id') as $id) {
            $a = is_string($id) ? Activity::query()->find($id) : null;
            if (! $a instanceof Activity) {
                continue;
            }
            foreach ($this->credits($a->id, $event->personId) as $c) {
                $left = $this->available($a, $c, true);
                if ($left <= 0) {
                    continue;
                }
                $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->whereNull('closed_at')->increment('expired_cents', $left, [
                    'closed_at' => now(), 'closed_by' => null, 'note' => 'dati della persona cancellati',
                ]);
                $this->audit->record('course.credit_expired', 'app.activities', $a->id, ['cents' => $left]);
            }
        }
    }

    /** Avviso 30 giorni prima della scadenza, una volta sola per riga, a chi ha ancora qualcosa a favore. Restituisce gli avvisi. */
    public function expiryNotices(string $today, bool $send = true): int
    {
        $limit = date('Y-m-d', (int) strtotime($today.' +30 days'));
        $n = 0;
        foreach ($this->connection()->table('app.lesson_credits')->whereNull('closed_at')->whereNull('notified_at')->where('status', 'open')
            ->where('expires_on', '>=', $today)->where('expires_on', '<=', $limit)->get(['id', 'activity_id', 'person_id']) as $r) {
            $v = get_object_vars($r);
            $a = Activity::query()->find(is_string($v['activity_id'] ?? null) ? $v['activity_id'] : '');
            if (! $a instanceof Activity) {
                continue;
            }
            $c = null;
            foreach ($this->credits($a->id, is_string($v['person_id'] ?? null) ? $v['person_id'] : '') as $x) {
                if ($x['id'] === ($v['id'] ?? null)) {
                    $c = $x;
                }
            }
            $left = $c === null ? 0 : $this->available($a, $c);
            if ($c === null || $left <= 0) {
                continue;
            }
            if ($send) {
                [$to, $for] = $this->recipient($c['person_id']);
                if ($to !== null) {
                    $who = $for === null ? 'hai '.Money::format($left).' a favore' : 'ci sono '.Money::format($left).' a favore di '.$for;
                    $this->notify($to, 'Importo a favore in scadenza: '.$a->name, 'per la lezione di «'.$a->name.'» del '.date('d/m/Y', (int) strtotime($c['lesson_date'])).' '.$who
                        .' fino al '.date('d/m/Y', (int) strtotime($c['expires_on'])).'. Si scalano dal prossimo rinnovo del corso; senza rinnovo, si può chiedere alla segreteria la restituzione entro quella data. Dopo, restano all\'associazione come contributo per le attività dell\'associazione.');
                }
                $this->connection()->table('app.lesson_credits')->where('id', $c['id'])->update(['notified_at' => now()]);
            }
            $n++;
        }

        return $n;
    }

    /**
     * A chi scrivere per una persona: la sua email; senza, il tutore (minore) o il socio ospitante (ospite), con il nome.
     *
     * @return array{0: array{email: string, first_name: string}|null, 1: string|null}
     */
    private function recipient(string $personId): array
    {
        $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'last_name', 'email', 'host_person_id']);
        $v = $p === null ? [] : get_object_vars($p);
        $s = static fn (array $x, string $k): string => is_string($x[$k] ?? null) ? $x[$k] : '';
        if (filter_var($s($v, 'email'), FILTER_VALIDATE_EMAIL) !== false) {
            return [['email' => $s($v, 'email'), 'first_name' => $s($v, 'first_name')], null];
        }
        $name = trim($s($v, 'first_name').' '.$s($v, 'last_name'));
        $guardian = $this->connection()->table('app.guardians')->where('person_id', $personId)->orderByDesc('is_operative')->value('guardian_person_id');
        $other = is_string($guardian) ? $guardian : ($s($v, 'host_person_id') !== '' ? $s($v, 'host_person_id') : null);
        if ($other === null) {
            return [null, null];
        }
        $g = $this->connection()->table('app.people')->where('id', $other)->first(['first_name', 'email']);
        $gv = $g === null ? [] : get_object_vars($g);

        return filter_var($s($gv, 'email'), FILTER_VALIDATE_EMAIL) !== false ? [['email' => $s($gv, 'email'), 'first_name' => $s($gv, 'first_name')], $name] : [null, null];
    }

    /** @param  array{email: string, first_name: string}  $to */
    private function notify(array $to, string $subject, string $line): void
    {
        try {
            ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
            Notification::route('mail', $to['email'])->notify(new GroupBookingNotification($subject, 'Ciao '.$to['first_name'].',', [$line], $area, $org));
        } catch (Throwable $e) {
            report($e);
        }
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

    /**
     * L'email della lezione annullata in un mese fissato (Q4): una per persona e lezione, anche a chi non ha pagato. Senza
     * email della persona, al tutore o al socio ospitante.
     */
    private function mailCancelled(Activity $a, string $personId, string $date, bool $paid, int $price): void
    {
        try {
            [$to, $for] = $this->recipient($personId);
            if ($to === null) {
                return;
            }
            $c = null;
            foreach ($this->credits($a->id, $personId) as $x) {
                if ($x['lesson_date'] === $date) {
                    $c = $x;
                }
            }
            if ($c === null) {
                return;
            }
            $amount = $this->available($a, $c);
            $lesson = 'la lezione di «'.$a->name.'» del '.date('d/m/Y', (int) strtotime($date)).' è annullata'.($for === null ? '' : ' (per '.$for.')').'. ';
            if ($paid && $amount > 0) {
                $line = $lesson.Money::format($amount).' restano a '.($for === null ? 'tuo favore' : 'suo favore').' e si scalano dal prossimo rinnovo del corso, oppure si può concordare con la segreteria il recupero della lezione o la restituzione. L\'importo vale fino al '.date('d/m/Y', (int) strtotime($c['expires_on'])).'.';
            } elseif (! $paid) {
                $line = $lesson.'Il contributo di '.self::monthName($c['month']).' scende di '.Money::format($price).': si paga una lezione in meno.';
            } else {
                return;
            }
            $this->notify($to, 'Lezione annullata: '.$a->name, $line);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** «Ricalcola il mese» ha cambiato il dovuto di una persona: una email (Q4 esteso al ricalcolo, Audit 30/11/2026). */
    public function mailMonthChanged(Activity $a, string $personId, string $month, int $diffCents, int $diffLessons): void
    {
        try {
            [$to, $for] = $this->recipient($personId);
            if ($to === null || $diffCents === 0) {
                return;
            }
            $n = abs($diffLessons);
            $lessons = $n === 1 ? 'una lezione' : $n.' lezioni';
            $this->notify($to, 'Lezioni del mese cambiate: '.$a->name, 'le lezioni di «'.$a->name.'» di '.self::monthName($month).' sono state ricalcolate'.($for === null ? '' : ' (per '.$for.')').'. Il contributo di '
                .self::monthName($month).($diffCents < 0 ? ' scende di ' : ' sale di ').Money::format(abs($diffCents)).($n > 0 ? ': si paga'.($n === 1 ? ' ' : 'no ').$lessons.($diffLessons < 0 ? ' in meno.' : ' in più.') : '.'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function monthName(string $month): string
    {
        $names = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

        return $names[(int) substr($month, 5, 2) - 1].' '.substr($month, 0, 4);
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
