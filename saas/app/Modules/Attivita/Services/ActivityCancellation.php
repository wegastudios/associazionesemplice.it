<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\EnrollmentClosed;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Rules\Fruition;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Funds;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgTexts;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * «Annulla l'attività» (dal plugin, ActivityReset::delete, passo R3; nel gestionale nessuna riga si cancella: l'attività si
 * archivia). Il già fruito resta in prima nota. Con la restituzione: gli incassi non fruiti si restituiscono per intero e di
 * un mese di corso in parte svolto la quota delle lezioni non tenute (storni dell'entrata, sulla voce dell'incasso a cui puntano).
 * Con l'annullamento: gli incassi non fruiti si annullano (solo negli anni aperti e con la ricevuta propria), con le
 * restituzioni che li compensavano; le altre spese solo se lo si sceglie. Gli importi a favore aperti si restituiscono sempre, i
 * mesi pagati nella moneta seguono la sua regola. Date future e prenotazioni si annullano, le iscrizioni si chiudono
 * all'ultimo mese frequentato (o si segnano cancellate se non è stato frequentato niente).
 *
 * @phpstan-import-type Context from Fruition
 *
 * @phpstan-type Income array{id: string, date: string, fiscal_year: int, cents: int, refunded: int, person_id: string|null, payer_id: string|null, month: string|null, account_id: string, method: string, vat_rate: int|null, receipt_id: string|null}
 * @phpstan-type Plan array{income: Income, session: string|null, fruited: bool, refund: int}
 * @phpstan-type Preview array{name: string, sessions: int, bookings: int, enrollments: int, refund_count: int, refund_cents: int, partial_count: int, partial_cents: int, void_count: int, void_cents: int, kept_count: int, kept_cents: int, expense_count: int, expense_cents: int, favor_cents: int, can_void: bool, recipients: int, blockers: list<string>}
 */
final readonly class ActivityCancellation
{
    public const REFUND = 'refund';

    public const VOID = 'void';

    private const CHECKOUT_MINUTES = 30;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private ActivityService $activities,
        private SessionService $sessions,
        private FruitionContext $fruition,
        private Ledger $ledger,
        private AuditLog $audit,
    ) {}

    /** @return Preview */
    public function preview(string $activityId): array
    {
        $a = $this->activities->find($activityId);
        if ($a->archived_at !== null) {
            throw new ActivityError('L\'attività è già archiviata.');
        }
        $ctx = $this->fruition->for($a);
        $plan = $this->plan($a, $ctx);
        $out = ['name' => $a->name, 'sessions' => count($this->futureSessions($a, $ctx)), 'bookings' => count($this->futureBookings($a, $ctx)),
            'enrollments' => Enrollment::query()->where('activity_id', $a->id)->whereNull('end_month')->count(),
            'refund_count' => 0, 'refund_cents' => 0, 'partial_count' => 0, 'partial_cents' => 0, 'void_count' => 0, 'void_cents' => 0, 'kept_count' => 0, 'kept_cents' => 0,
            'expense_count' => 0, 'expense_cents' => 0, 'favor_cents' => $this->favor($a), 'can_void' => true, 'recipients' => count($this->recipients($a, $ctx)), 'blockers' => []];
        $voidIds = [];
        foreach ($plan as $p) {
            $left = $p['income']['cents'] - $p['income']['refunded'];
            if ($p['fruited']) {
                $out['kept_count']++;
                $out['kept_cents'] += $left - $p['refund'];
                if ($p['refund'] > 0) {
                    $out['partial_count']++;
                    $out['partial_cents'] += $p['refund'];
                }
            } else {
                $out['void_count']++;
                $out['void_cents'] += $left;
                $voidIds[] = $p['income']['id'];
            }
            if ($p['refund'] > 0) {
                $out['refund_count']++;
                $out['refund_cents'] += $p['refund'];
            }
        }
        foreach ($plan as $p) {
            if (! $p['fruited'] && ! ($this->yearOpen($p['income']['fiscal_year']) && $this->receiptOnly($p['income'], $voidIds))) {
                $out['can_void'] = false;
            }
        }
        foreach ($this->ledger->activityExpenses($a->id) as $x) {
            if ($x['refund_of'] === null && ! $x['reversal']) { // le restituzioni non sono spese dell'attività
                $out['expense_count']++;
                $out['expense_cents'] += $x['cents'];
            }
        }
        if ($this->onlineOpen($a->id)) {
            $out['blockers'][] = 'C\'è un pagamento online appena aperto per questa attività: aspetta che finisca (al massimo 30 minuti) prima di annullarla.';
        }

        return $out;
    }

    /**
     * Annulla l'attività.
     *
     * @return array{refunds: int, refund_cents: int, voided: int, expenses_voided: int, favor_cents: int, notified: int, fund_released: int}
     *
     * @throws ActivityError
     */
    public function cancel(string $activityId, string $mode, bool $voidCosts, bool $notify): array
    {
        if (! in_array($mode, [self::REFUND, self::VOID], true)) {
            throw new ActivityError('Scegli cosa fare delle somme incassate.');
        }
        $p = $this->preview($activityId);
        if ($p['blockers'] !== []) {
            throw new ActivityError($p['blockers'][0]);
        }
        if ($mode === self::VOID && ! $p['can_void']) {
            throw new ActivityError('Questi incassi non si possono annullare (anno fiscale chiuso o ricevuta con altri incassi): scegli la restituzione.');
        }
        $a = $this->activities->find($activityId);
        $ctx = $this->fruition->for($a);
        $mailTo = $notify ? $this->recipients($a, $ctx) : [];
        $today = now('Europe/Rome')->toDateString();
        $sum = ['refunds' => 0, 'refund_cents' => 0, 'voided' => 0, 'expenses_voided' => 0, 'favor_cents' => 0, 'notified' => 0, 'fund_released' => 0];
        $this->connection()->transaction(function () use ($a, $ctx, $mode, $voidCosts, $today, &$sum): void {
            Activity::query()->whereKey($a->id)->lockForUpdate()->value('id');
            $plan = $this->plan($a, $ctx);
            $voided = [];
            try {
                foreach ($plan as $x) {
                    $m = $x['income'];
                    if ($mode === self::REFUND && $x['refund'] > 0) {
                        // Storno dell'entrata, sulla voce dell'incasso restituito (decisione del titolare 1/12/2026).
                        $this->ledger->recordExpense(new Expense($today, $m['account_id'], $this->ledger->reversalCategory($m['id']), $x['refund'], PaymentMethod::tryFrom($m['method']),
                            mb_substr('Storno: restituzione di un incasso del '.date('d/m/Y', (int) strtotime($m['date'])).($x['fruited'] ? ' (contributo non usato)' : '').' — attività annullata: '.$a->name, 0, 255),
                            $m['payer_id'] ?? $m['person_id'], null, $m['vat_rate'], $a->id, false, $m['id'], reversal: true));
                        // Cade la quota del referente per la parte restituita; quella del già svolto resta (Audit, decisione 8).
                        app(LessonFunds::class)->takeForIncomes([$m['id'] => $m['cents'] > 0 ? $x['refund'] / $m['cents'] : 1.0], 'attività annullata');
                        $sum['refunds']++;
                        $sum['refund_cents'] += $x['refund'];
                    } elseif ($mode === self::VOID && ! $x['fruited']) {
                        $this->ledger->void($m['id'], 'Attività annullata: '.$a->name.' (incasso annullato)');
                        $voided[] = $m['id'];
                        $sum['voided']++;
                    }
                }
                if ($mode === self::VOID) {
                    foreach ($this->ledger->activityExpenses($a->id) as $e) {
                        if ($e['refund_of'] !== null && in_array($e['refund_of'], $voided, true)) {
                            $this->ledger->void($e['id'], 'Attività annullata: '.$a->name.' (restituzione annullata insieme all\'incasso)');
                        } elseif ($voidCosts && $e['refund_of'] === null && ! $e['reversal'] && $this->yearOpen($e['fiscal_year'])) {
                            $this->ledger->void($e['id'], 'Attività annullata: '.$a->name.' (spesa annullata)');
                            $sum['expenses_voided']++;
                        }
                    }
                }
            } catch (LedgerError $e) {
                throw new ActivityError($e->getMessage(), 0, $e);
            }
            // Gli importi a favore si restituiscono sempre, come alla cancellazione di un'iscrizione (Audit, 30/11/2026): sono
            // soldi versati per lezioni non tenute e, chiusa l'attività, nessuno li scalerebbe più. Dopo gli annullamenti:
            // quelli dei mesi con l'incasso annullato non restano a favore.
            $sum['favor_cents'] = $this->refundFavor($a, $today);
            foreach ($this->futureBookings($a, $ctx) as $b) {
                $b->status = 'cancelled';
                $b->cancelled_at = now()->toImmutable();
                $b->save();
            }
            foreach ($this->futureSessions($a, $ctx) as $s) {
                $s->cancelled_at = now()->toImmutable();
                $s->save();
            }
            $this->closeEnrollments($a, $ctx);
            // Regola dei fondi del plugin (2A, «evento eliminato»): gli accantonamenti restano, il residuo si libera oggi e il
            // fondo a zero si chiude. Dopo gli annullamenti, così un rimborso annullato ha già riaperto il fondo.
            $funds = app(Funds::class);
            if ($funds->enabled()) {
                $sum['fund_released'] = $funds->releaseRest($a->id, $a->name);
            }
            $a->archived_at = now()->toImmutable();
            $a->save();
            $this->audit->record('activity.cancelled', 'app.activities', $a->id, ['name' => $a->name, 'mode' => $mode, 'refunds' => $sum['refunds'], 'refund_cents' => $sum['refund_cents'],
                'voided' => $sum['voided'], 'expenses_voided' => $sum['expenses_voided']]);
        });
        foreach ($mailTo as $person) { // a cose fatte, fuori dalla transazione
            $sum['notified'] += $this->mail($a, $person, $mode === self::REFUND && ($sum['refunds'] > 0 || $sum['favor_cents'] > 0)) ? 1 : 0;
        }

        return $sum;
    }

    /**
     * Per ogni incasso non stornato: fruito o no e quanto si restituirebbe.
     *
     * @param  Context  $ctx
     * @return list<Plan>
     */
    private function plan(Activity $a, array $ctx): array
    {
        $sessionOf = [];
        // Con un posto ceduto l'incasso conta per la prenotazione di chi l'ha ricevuto (che può aver cambiato data).
        foreach ($this->connection()->table('app.booking_payments as p')->leftJoin('app.booking_payment_moves as m', 'm.transaction_id', '=', 'p.transaction_id')
            ->join('app.session_bookings as b', static fn (JoinClause $j) => $j->whereRaw('b.id = coalesce(m.booking_id, p.booking_id)'))
            ->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')->where('s.activity_id', $a->id)->get(['p.transaction_id', 'b.session_id']) as $r) {
            $v = get_object_vars($r);
            if (is_string($v['transaction_id'] ?? null) && is_string($v['session_id'] ?? null)) {
                $sessionOf[$v['transaction_id']] = $v['session_id'];
            }
        }
        $out = [];
        $dates = [];
        foreach ($this->ledger->activityIncomes($a->id) as $m) {
            $left = $m['cents'] - $m['refunded'];
            if ($left <= 0) {
                continue; // già restituito (per esempio con la cancellazione della singola iscrizione)
            }
            $session = $sessionOf[$m['id']] ?? null;
            $fruited = Fruition::fruited($session, $m['month'], $ctx);
            $month = $m['month'];
            if ($session === null && $month !== null && preg_match('/^\d{4}-\d{2}$/', $month) === 1 && ($fruited || CourseMonths::applies($a))) {
                $dates[$month] ??= $this->fruition->monthDates($a, $month);
                // Le lezioni annullate del mese (già a favore) escono dal conto e dall'importo, anche a mese non iniziato.
                [$base, $kept] = $this->fruition->withoutCancelled($a, $m['cents'], $dates[$month], $m['person_id'], $month);
                $part = Fruition::refundCents($base, null, $month, $ctx, $kept, $this->fruition->since($a, $m['person_id'], $month));
                $refund = max(0, min($left, $part - $m['refunded']));
            } else {
                $refund = $fruited ? 0 : $left;
            }
            $out[] = ['income' => $m, 'session' => $session, 'fruited' => $fruited, 'refund' => $refund];
        }

        return $out;
    }

    /**
     * @param  Context  $ctx
     * @return list<ActivitySession>
     */
    private function futureSessions(Activity $a, array $ctx): array
    {
        return array_values(ActivitySession::query()->where('activity_id', $a->id)->whereNull('cancelled_at')->get()
            ->filter(static fn (ActivitySession $s): bool => ! Fruition::occurred($s->session_date->format('Y-m-d'), is_string($s->start_time) ? $s->start_time : '', $ctx['today'], $ctx['now']))->all());
    }

    /**
     * @param  Context  $ctx
     * @return list<SessionBooking>
     */
    private function futureBookings(Activity $a, array $ctx): array
    {
        $ids = array_map(static fn (ActivitySession $s): string => $s->id, $this->futureSessions($a, $ctx));

        return $ids === [] ? [] : array_values(SessionBooking::query()->whereIn('session_id', $ids)->where('status', 'booked')->get()->all());
    }

    /**
     * Chi avvisare: iscritti attivi e prenotati alle date future, con l'email.
     *
     * @param  Context  $ctx
     * @return list<array{email: string, first_name: string}>
     */
    private function recipients(Activity $a, array $ctx): array
    {
        $ids = Enrollment::query()->where('activity_id', $a->id)->whereNull('end_month')->pluck('person_id')->all();
        foreach ($this->futureBookings($a, $ctx) as $b) {
            $ids[] = $b->person_id;
        }
        $out = [];
        foreach ($this->connection()->table('app.people')->whereIn('id', array_values(array_unique(array_filter($ids, is_string(...)))))->get(['email', 'first_name']) as $p) {
            $v = get_object_vars($p);
            $email = is_string($v['email'] ?? null) ? $v['email'] : '';
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $out[] = ['email' => $email, 'first_name' => is_string($v['first_name'] ?? null) ? $v['first_name'] : ''];
            }
        }

        return $out;
    }

    /**
     * Chiude le iscrizioni attive all'ultimo mese frequentato (o le segna cancellate se non è stato frequentato niente); i mesi
     * pagati nella moneta dopo quel mese seguono la regola della moneta.
     *
     * @param  Context  $ctx
     */
    private function closeEnrollments(Activity $a, array $ctx): void
    {
        $held = array_values(array_filter($ctx['held'], static fn (string $d): bool => Fruition::occurred($d, '', $ctx['today'], $ctx['now'])));
        foreach (Enrollment::query()->where('activity_id', $a->id)->whereNull('end_month')->get() as $e) {
            $mine = array_filter($held, static fn (string $d): bool => substr($d, 0, 7) >= $e->start_month);
            $last = $mine === [] ? null : substr((string) max($mine), 0, 7);
            Event::dispatch(new EnrollmentClosed($a->id, $e->person_id, $last ?? date('Y-m', (int) strtotime($e->start_month.'-01 -1 month'))));
            if ($last === null) {
                $e->cancelled_at = now()->toIso8601String();
            } else {
                $e->end_month = $last;
                $this->connection()->table('app.course_month_dues')->where('activity_id', $a->id)->where('person_id', $e->person_id)->where('month', '>', $last)->delete();
            }
            $e->save();
        }
    }

    private function favor(Activity $a): int
    {
        if (! CourseMonths::applies($a)) {
            return 0;
        }
        $svc = app(LessonCreditService::class);

        return array_sum(array_map(static fn (array $c): int => $svc->available($a, $c), $svc->credits($a->id)));
    }

    /** Restituisce gli importi a favore aperti, ognuno sul conto dell'ultimo incasso della persona per il corso. */
    private function refundFavor(Activity $a, string $today): int
    {
        if ($this->favor($a) <= 0) {
            return 0;
        }
        $svc = app(LessonCreditService::class);
        $total = 0;
        foreach ($svc->credits($a->id) as $c) {
            if ($svc->available($a, $c) <= 0) {
                continue;
            }
            $last = $this->ledger->activityIncomes($a->id, $c['person_id']);
            $last = $last === [] ? null : $last[count($last) - 1];
            if ($last !== null) {
                $total += $svc->refund($a->id, $c['id'], $last['account_id'], $today, $last['method']);
            }
        }

        return $total;
    }

    private function yearOpen(int $year): bool
    {
        return ! $this->connection()->table('app.fiscal_years')->where('year', $year)->where('status', 'closed')->exists();
    }

    /**
     * @param  Income  $m
     * @param  list<string>  $alsoVoided
     */
    private function receiptOnly(array $m, array $alsoVoided): bool
    {
        return $m['receipt_id'] === null || array_diff($this->ledger->receiptTransactions($m['receipt_id']), $alsoVoided) === [];
    }

    private function onlineOpen(string $activityId): bool
    {
        $bookings = $this->connection()->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')->where('s.activity_id', $activityId)->pluck('b.id')->all();
        $q = $this->connection()->table('app.online_payments')->whereIn('status', ['created', 'pending'])->where('created_at', '>', now()->subMinutes(self::CHECKOUT_MINUTES));

        return $q->where(static function (QueryBuilder $w) use ($activityId, $bookings): void {
            $w->whereRaw('items::text LIKE ?', ['%:'.$activityId.':%']);
            foreach ($bookings as $b) {
                if (is_string($b)) {
                    $w->orWhereRaw('items::text LIKE ?', ['%"b:'.$b.'"%']);
                }
            }
        })->exists();
    }

    /** @param  array{email: string, first_name: string}  $to */
    private function mail(Activity $a, array $to, bool $refund): bool
    {
        try {
            ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
            $course = $a->kind === ActivityKind::Course;
            Notification::route('mail', $to['email'])->notify(new GroupBookingNotification(OrgTexts::say($course ? 'Corso annullato: {attivita}' : 'Evento annullato: {attivita}', ['attivita' => $a->name]), 'Ciao '.$to['first_name'].',', [
                OrgTexts::say($course ? 'il corso «{attivita}» è stato annullato.{rimborso} Ci dispiace per il disagio.' : 'l\'evento «{attivita}» è stato annullato.{rimborso} Ci dispiace per il disagio.',
                    ['attivita' => $a->name, 'rimborso' => $refund ? ' '.OrgTexts::say('Se avevi versato un contributo ti verrà restituito: la segreteria ti contatterà.') : '']),
            ], $area, $org));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
