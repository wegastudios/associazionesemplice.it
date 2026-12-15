<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\EnrollmentClosed;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Rules\Fruition;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgTexts;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Cancellare una singola iscrizione a un corso o una prenotazione a una data, decidendo la sorte degli incassi (dal plugin,
 * ActivityReset::delete_registration, passo R2). Il già fruito resta in prima nota così com'è; il resto si restituisce
 * (storno dell'entrata sulla voce dell'incasso a cui punta, stesso conto e modo) oppure si annulla (solo negli anni aperti e se la
 * ricevuta non comprende altri incassi). Gli importi a favore aperti si restituiscono insieme; i mesi pagati nella moneta
 * interna seguono la regola della moneta (EnrollmentClosed). Un pagamento online aperto blocca.
 *
 * @phpstan-type Income array{id: string, date: string, fiscal_year: int, cents: int, refunded: int, person_id: string|null, payer_id: string|null, month: string|null, account_id: string, method: string, vat_rate: int|null, receipt_id: string|null}
 * @phpstan-type Preview array{activity: string, person: string, session_date: string|null, open: list<array{id: string, date: string, cents: int, voidable: bool}>, open_cents: int, kept_count: int, kept_cents: int, debt_cents: int, credit_cents: int, favor_cents: int, can_void: bool, blockers: list<string>}
 */
final readonly class RegistrationCancellation
{
    public const REFUND = 'refund';

    public const VOID = 'void';

    /** Minuti in cui un pagamento online appena aperto blocca (come la moneta, D5). */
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

    /** Testo per l'anteprima: cosa resta in prima nota del periodo già frequentato (come il plugin, kept_text). */
    public static function keptText(int $keptCount, int $keptCents, int $debt, int $credit): string
    {
        $out = '';
        if ($keptCount > 0) {
            $out = 'Gli incassi del periodo già frequentato ('.Money::format($keptCents).') restano in prima nota: non vengono restituiti né annullati.';
        }
        if ($debt > 0) {
            $out .= ' Per il periodo già frequentato mancano '.Money::format($debt).': restano da incassare a parte.';
        }
        if ($credit > 0) {
            $out .= ' Per il periodo già frequentato sono stati versati '.Money::format($credit).' in più: restituiscili a mano.';
        }

        return trim($out);
    }

    /** @return Preview */
    public function preview(string $activityId, string $personId, ?string $bookingId = null): array
    {
        [$a, $booking] = $this->target($activityId, $personId, $bookingId);
        $ctx = $this->fruition->for($a);
        $sessionId = $booking?->session_id;
        $open = [];
        $openCents = 0;
        $keptCount = 0;
        $keptCents = 0;
        $canVoid = true;
        foreach ($this->incomes($a, $personId, $booking) as $m) {
            $left = $m['cents'] - $m['refunded'];
            if ($left <= 0) {
                continue; // già restituito
            }
            if (Fruition::fruited($sessionId, $m['month'], $ctx)) {
                $keptCount++;
                $keptCents += $left;

                continue;
            }
            $voidable = $m['refunded'] === 0 && $this->yearOpen($m['fiscal_year']) && $this->receiptOnly($m, []);
            // Corsi a lezioni: la lezione annullata già a favore si restituisce a parte, non anche con l'incasso (giro sulla demo, 1/12/2026).
            $refundable = $left;
            if (CourseMonths::applies($a) && $m['month'] !== null && preg_match('/^\d{4}-\d{2}$/', $m['month']) === 1) {
                [$base] = $this->fruition->withoutCancelled($a, $m['cents'], $this->fruition->monthDates($a, $m['month']), $m['person_id'], $m['month']);
                $refundable = max(0, min($left, $base - $m['refunded']));
            }
            $open[] = ['id' => $m['id'], 'date' => $m['date'], 'cents' => $refundable, 'voidable' => $voidable];
            $openCents += $refundable;
            $canVoid = $canVoid && $voidable;
        }
        $openIds = array_column($open, 'id');
        if ($open !== []) { // la ricevuta può comprendere più incassi di questa stessa iscrizione
            $canVoid = true;
            foreach ($this->incomes($a, $personId, $booking) as $m) {
                if (in_array($m['id'], $openIds, true) && ! ($m['refunded'] === 0 && $this->yearOpen($m['fiscal_year']) && $this->receiptOnly($m, $openIds))) {
                    $canVoid = false;
                }
            }
        }
        [$debt, $credit] = $booking === null ? $this->residue($a, $personId) : [0, 0];
        $favor = $booking === null ? $this->favor($a, $personId) : 0;
        // Il versato in più che è già un importo a favore si restituisce insieme: non va anche «restituito a mano».
        $credit = max(0, $credit - $favor);
        $blockers = [];
        if ($this->onlineOpen($a->id, $personId, $booking)) {
            $blockers[] = 'C\'è un pagamento online appena aperto per questa iscrizione: aspetta che finisca (al massimo 30 minuti) prima di cancellarla.';
        }

        return ['activity' => $a->name, 'person' => $this->personName($personId), 'session_date' => $booking === null ? null : $this->sessions->session($booking->session_id)->session_date->format('Y-m-d'),
            'open' => $open, 'open_cents' => $openCents, 'kept_count' => $keptCount, 'kept_cents' => $keptCents, 'debt_cents' => $debt, 'credit_cents' => $credit,
            'favor_cents' => $favor, 'can_void' => $open !== [] && $canVoid, 'blockers' => $blockers];
    }

    /**
     * Cancella l'iscrizione (o la prenotazione) e restituisce o annulla gli incassi non fruiti.
     *
     * @return array{refunds: int, refund_cents: int, voided: int, favor_cents: int, notified: bool}
     *
     * @throws ActivityError
     */
    public function cancel(string $activityId, string $personId, ?string $bookingId, string $mode, bool $notify, ?string $userId): array
    {
        if (! in_array($mode, [self::REFUND, self::VOID], true)) {
            throw new ActivityError('Scegli cosa fare delle somme incassate.');
        }
        $p = $this->preview($activityId, $personId, $bookingId);
        if ($p['blockers'] !== []) {
            throw new ActivityError($p['blockers'][0]);
        }
        if ($mode === self::VOID && $p['open'] !== [] && ! $p['can_void']) {
            throw new ActivityError('Questi incassi non si possono annullare (anno fiscale chiuso, già in parte restituiti o in una ricevuta con altri incassi): scegli la restituzione.');
        }
        [$a, $booking] = $this->target($activityId, $personId, $bookingId);
        $today = now('Europe/Rome')->toDateString();
        $sum = ['refunds' => 0, 'refund_cents' => 0, 'voided' => 0, 'favor_cents' => 0, 'notified' => false];
        $who = $p['person'];
        $lastFruited = null;
        $this->connection()->transaction(function () use ($a, $booking, $personId, $p, $mode, $today, $who, &$sum, &$lastFruited): void {
            $openIds = array_column($p['open'], 'id');
            $refundOf = array_column($p['open'], 'cents', 'id');
            foreach ($this->incomes($a, $personId, $booking) as $m) {
                if (! in_array($m['id'], $openIds, true)) {
                    $lastFruited = max($lastFruited ?? '', $m['month'] ?? substr($m['date'], 0, 7));

                    continue;
                }
                try {
                    if ($mode === self::REFUND) {
                        $cents = $refundOf[$m['id']] ?? 0;
                        if ($cents <= 0) {
                            continue;
                        }
                        // Storno dell'entrata, sulla voce dell'incasso restituito (decisione del titolare 1/12/2026).
                        $this->ledger->recordExpense(new Expense($today, $m['account_id'], $this->ledger->reversalCategory($m['id']), $cents, PaymentMethod::tryFrom($m['method']),
                            mb_substr('Storno: restituzione di un incasso del '.date('d/m/Y', (int) strtotime($m['date'])).' — iscrizione cancellata: '.$a->name.' ('.$who.')', 0, 255),
                            $m['payer_id'] ?? $m['person_id'], null, $m['vat_rate'], $a->id, false, $m['id'], reversal: true));
                        // La quota accantonata per il referente cade con l'incasso restituito (E5); annullato, esce da sola.
                        app(LessonFunds::class)->takeForIncomes([$m['id'] => $m['cents'] > 0 ? $cents / $m['cents'] : 1.0], 'iscrizione cancellata');
                        $sum['refunds']++;
                        $sum['refund_cents'] += $cents;
                    } else {
                        $this->ledger->void($m['id'], 'Iscrizione cancellata: '.$who.' (incasso annullato)');
                        $sum['voided']++;
                    }
                } catch (LedgerError $e) {
                    throw new ActivityError($e->getMessage(), 0, $e);
                }
            }
            if ($booking !== null) {
                if ($booking->status === 'booked') {
                    $this->sessions->cancelBooking($booking->id);
                }
            } else {
                $sum['favor_cents'] = $this->refundFavor($a, $personId, $today);
                $this->closeEnrollment($a, $personId, $lastFruited);
            }
            $this->audit->record('registration.cancelled', 'app.activities', $a->id, ['person_id' => $personId, 'booking' => $booking?->id, 'mode' => $mode,
                'refunds' => $sum['refunds'], 'refund_cents' => $sum['refund_cents'], 'voided' => $sum['voided'], 'kept_cents' => $p['kept_cents']]);
        });
        if ($notify) {
            $sum['notified'] = $this->mail($a, $personId, $p['session_date'], $mode === self::REFUND && ($sum['refunds'] > 0 || $sum['favor_cents'] > 0));
        }

        return $sum;
    }

    /** @return array{0: Activity, 1: SessionBooking|null} */
    private function target(string $activityId, string $personId, ?string $bookingId): array
    {
        $a = $this->activities->find($activityId);
        if ($bookingId !== null) {
            $b = $this->sessions->booking($bookingId);
            if ($b->person_id !== $personId || $this->sessions->session($b->session_id)->activity_id !== $a->id) {
                throw new ActivityError('Prenotazione non trovata.');
            }

            return [$a, $b];
        }
        if ($a->kind->usesSessions() || ! Enrollment::query()->where('activity_id', $a->id)->where('person_id', $personId)->exists()) {
            throw new ActivityError('Iscrizione non trovata.');
        }

        return [$a, null];
    }

    /** @return list<Income> */
    private function incomes(Activity $a, string $personId, ?SessionBooking $booking): array
    {
        if ($booking === null) {
            return $this->ledger->activityIncomes($a->id, $personId);
        }
        $ids = array_values(array_filter($this->connection()->table('app.booking_payments')->where('booking_id', $booking->id)->pluck('transaction_id')->all(), is_string(...)));

        return $ids === [] ? [] : $this->ledger->activityIncomes($a->id, null, $ids);
    }

    private function yearOpen(int $year): bool
    {
        return ! $this->connection()->table('app.fiscal_years')->where('year', $year)->where('status', 'closed')->exists();
    }

    /**
     * La ricevuta dell'incasso non comprende altri incassi oltre a quelli in $alsoVoided (annullarla non tocca altro).
     *
     * @param  Income  $m
     * @param  list<string>  $alsoVoided
     */
    private function receiptOnly(array $m, array $alsoVoided): bool
    {
        if ($m['receipt_id'] === null) {
            return true;
        }

        return array_diff($this->ledger->receiptTransactions($m['receipt_id']), [$m['id'], ...$alsoVoided]) === [];
    }

    /**
     * Il periodo già frequentato: quanto manca (debito) e quanto è stato versato in più (credito), mese per mese.
     *
     * @return array{0: int, 1: int}
     */
    private function residue(Activity $a, string $personId): array
    {
        $debt = 0;
        $credit = 0;
        $ctx = $this->fruition->for($a);
        foreach ($this->activities->status($a) as $s) {
            if ($s['person_id'] !== $personId) {
                continue;
            }
            foreach ($s['summary']['months'] as $m) {
                if ($m['due'] > 0 && Fruition::fruited(null, $m['month'], $ctx)) {
                    $debt += max(0, $m['due'] - $m['paid']);
                    $credit += max(0, $m['paid'] - $m['due']);
                }
            }
        }

        return [$debt, $credit];
    }

    /** Gli importi a favore aperti della persona per questo corso (passo C5). */
    private function favor(Activity $a, string $personId): int
    {
        if (! CourseMonths::applies($a)) {
            return 0;
        }
        $svc = app(LessonCreditService::class);

        return array_sum(array_map(static fn (array $c): int => $svc->available($a, $c), $svc->credits($a->id, $personId)));
    }

    /** Restituisce gli importi a favore aperti sul conto dell'ultimo incasso della persona per il corso. */
    private function refundFavor(Activity $a, string $personId, string $today): int
    {
        if ($this->favor($a, $personId) <= 0) {
            return 0;
        }
        $last = $this->ledger->activityIncomes($a->id, $personId);
        $last = $last === [] ? null : $last[count($last) - 1];
        if ($last === null) {
            return 0;
        }
        $svc = app(LessonCreditService::class);
        $total = 0;
        foreach ($svc->credits($a->id, $personId) as $c) {
            if ($svc->available($a, $c) > 0) {
                $total += $svc->refund($a->id, $c['id'], $last['account_id'], $today, $last['method']);
            }
        }

        return $total;
    }

    /** Chiude l'iscrizione: i mesi in moneta dopo l'ultimo frequentato seguono la regola della moneta; poi la riga si segna cancellata. */
    private function closeEnrollment(Activity $a, string $personId, ?string $lastFruited): void
    {
        $e = Enrollment::query()->where('activity_id', $a->id)->where('person_id', $personId)->firstOrFail();
        $last = $lastFruited ?? date('Y-m', (int) strtotime($e->start_month.'-01 -1 month'));
        Event::dispatch(new EnrollmentClosed($a->id, $personId, $last));
        $this->connection()->table('app.course_month_dues')->where('activity_id', $a->id)->where('person_id', $personId)->where('month', '>', $last)->delete();
        $e->cancelled_at = now()->toIso8601String();
        $e->save();
        // Il turno fisso torna libero dal mese dopo l'ultimo frequentato (corsi a turni, PR 5).
        app(CourseSlotService::class)->release($a->id, $personId, date('Y-m-d', (int) strtotime($last.'-01 12:00:00 UTC +1 month')));
    }

    private function onlineOpen(string $activityId, string $personId, ?SessionBooking $booking): bool
    {
        $like = $booking !== null ? '%"b:'.$booking->id.'"%' : '%:'.$activityId.':'.$personId.'%';

        return $this->connection()->table('app.online_payments')->whereIn('status', ['created', 'pending'])
            ->where('created_at', '>', now()->subMinutes(self::CHECKOUT_MINUTES))->whereRaw('items::text LIKE ?', [$like])->exists();
    }

    private function mail(Activity $a, string $personId, ?string $sessionDate, bool $refund): bool
    {
        try {
            $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'email']);
            $v = $p === null ? [] : get_object_vars($p);
            $email = is_string($v['email'] ?? null) ? $v['email'] : '';
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }
            $what = $sessionDate !== null ? 'prenotazione' : 'iscrizione';
            $line = OrgTexts::say('la tua {cosa} a «{attivita}»{data} è stata annullata.', ['cosa' => $what, 'attivita' => $a->name, 'data' => $sessionDate !== null ? ' del '.date('d/m/Y', (int) strtotime($sessionDate)) : ''])
                .($refund ? ' '.OrgTexts::say('Il contributo che avevi versato ti verrà restituito: la segreteria ti contatterà.') : '');
            ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
            Notification::route('mail', $email)->notify(new GroupBookingNotification(OrgTexts::say($sessionDate !== null ? 'Prenotazione annullata: {attivita}' : 'Iscrizione annullata: {attivita}', ['attivita' => $a->name]),
                'Ciao '.(is_string($v['first_name'] ?? null) ? $v['first_name'] : '').',', [$line], $area, $org));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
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
