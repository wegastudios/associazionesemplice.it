<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Payments;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CourseMonths;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Crediti\Contracts\CoinCoverage;
use App\Modules\Crediti\Contracts\Credits;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Contributi delle attività: mensilità dovute dei corsi (m:{attività}:{persona}:{mese}), contributo unico di corsi ed
 * eventi (e:{attività}:{persona}), prenotazioni alle date degli eventi (b:{prenotazione}).
 */
final readonly class ActivityDues implements PayableDues
{
    public function __construct(
        private ActivityService $activities,
        private SessionService $sessions,
        private CoinCoverage $coins,
        private Credits $credits,
    ) {}

    public function dues(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $out = [];
        // Iscrizioni delle persone e quelle di altri soci di cui una delle persone paga qualche mese (il primo, dal plugin).
        $mine = Enrollment::query()->whereIn('person_id', $personIds)->whereNull('end_month')->get();
        $forOthers = Enrollment::query()->whereIn('paid_by', $personIds)->whereNotIn('person_id', $personIds)->whereNotNull('paid_by_until')->get();
        $enrollments = [];
        foreach ([...$mine->all(), ...$forOthers->all()] as $e) {
            $enrollments[$e->activity_id.':'.$e->person_id] = $e;
        }
        $ids = array_values(array_unique(array_map(static fn (Enrollment $e): string => $e->activity_id, array_values($enrollments))));
        foreach (Activity::query()->whereIn('id', $ids)->whereNull('archived_at')->orderBy('name')->get() as $a) {
            $monthly = $a->kind === ActivityKind::Course && $a->billing !== Billing::Once;
            foreach ($this->activities->status($a) as $s) {
                $e = $enrollments[$a->id.':'.$s['person_id']] ?? null;
                if ($e === null) {
                    continue;
                }
                $own = in_array($s['person_id'], $personIds, true);
                if ($monthly) {
                    foreach ($s['summary']['unpaid_months'] as $m) {
                        $payer = $e->monthPayer($m['month']);
                        // Il mese lo paga chi ha iscritto la persona: sta tra i suoi dovuti, non tra quelli di chi partecipa.
                        $mineToPay = $payer === null ? $own && $s['active'] : in_array($payer, $personIds, true);
                        if ($m['missing'] > 0 && $mineToPay) {
                            $who = $payer === null ? $s['name'] : $s['name'].', '.$this->activities->otherMemberLabel($s['person_id']);
                            $out[] = ['key' => 'm:'.$a->id.':'.$s['person_id'].':'.$m['month'], 'person_id' => $payer ?? $s['person_id'], 'group' => 'Corsi',
                                'label' => $a->name.' · '.ActivityService::monthLabel($m['month']).self::lessonsText($a, $e, $m['month'], $s['fee']).' · '.$who, 'amount_cents' => $m['missing'],
                                'donation' => $this->activities->paysAsDonation($s['person_id'])];
                        }
                    }

                    continue;
                }
                if ($own && $s['active'] && ! $s['summary']['regular'] && $s['summary']['balance'] < 0) {
                    $out[] = ['key' => 'e:'.$a->id.':'.$s['person_id'], 'person_id' => $s['person_id'], 'group' => 'Corsi ed eventi',
                        'label' => $a->name.' · '.$s['name'], 'amount_cents' => -$s['summary']['balance'],
                        'donation' => $this->activities->paysAsDonation($s['person_id'])];
                }
            }
        }
        $bookings = SessionBooking::query()->join('app.activity_sessions as s', 's.id', '=', 'app.session_bookings.session_id')
            ->join('app.activities as a', 'a.id', '=', 's.activity_id')->join('app.people as p', 'p.id', '=', 'app.session_bookings.person_id')
            // Il contributo è di chi lo deve (dal plugin, debtor_id): chi ha prenotato per un'altra persona, altrimenti la persona.
            ->whereRaw('((app.session_bookings.booked_by IS NULL AND app.session_bookings.person_id = ANY (CAST(? AS uuid[]))) OR app.session_bookings.booked_by = ANY (CAST(? AS uuid[])))',
                [$ids = '{'.implode(',', array_filter($personIds, Str::isUuid(...))).'}', $ids])
            ->where('app.session_bookings.status', 'booked')->whereNull('s.cancelled_at')
            ->where('app.session_bookings.fee_due_cents', '>', 0)->orderBy('s.session_date')
            ->get(['app.session_bookings.*', 's.session_date', 'a.name as activity_name', 'p.first_name', 'p.last_name']);
        $paid = $this->sessions->settled(array_values($bookings->map(static fn (SessionBooking $b): string => $b->id)->all()));
        foreach ($bookings as $b) {
            $due = $b->fee_due_cents - ($paid[$b->id] ?? 0);
            if ($due > 0) {
                $date = $b->getAttribute('session_date');
                $who = $b->booked_by !== null ? $this->sessions->payerLabel($b) : trim(self::str($b->getAttribute('first_name')).' '.self::str($b->getAttribute('last_name')));
                $out[] = ['key' => 'b:'.$b->id, 'person_id' => $b->debtor(), 'group' => 'Eventi',
                    'label' => self::str($b->getAttribute('activity_name')).' · '.(is_string($date) ? date('d/m/Y', (int) strtotime($date)) : '').' · '.$who, 'amount_cents' => $due,
                    'donation' => $this->activities->paysAsDonation($b->person_id)];
            }
        }

        return $out;
    }

    public function owns(string $key): bool
    {
        return preg_match('/^[meb]:/', $key) === 1;
    }

    /** Riga d'incasso per la cassa della segreteria: stessa voce, persona, attività, mese e descrizione degli incassi di collect(). */
    public function line(string $key, int $cents, int $discountCents, string $note, string $date): array
    {
        try {
            if (preg_match('/^m:([0-9a-f-]{36}):([0-9a-f-]{36}):(\d{4}-\d{2})$/', $key, $m) === 1) {
                return $this->activities->dueLine($m[1], $m[2], $m[3], $cents, $discountCents);
            }
            if (preg_match('/^e:([0-9a-f-]{36}):([0-9a-f-]{36})$/', $key, $m) === 1) {
                return $this->activities->dueLine($m[1], $m[2], null, $cents, $discountCents);
            }
            if (preg_match('/^b:([0-9a-f-]{36})$/', $key, $m) === 1) {
                return $this->sessions->dueLine($m[1], $cents, $discountCents);
            }
        } catch (ActivityError|LedgerError $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
        throw new InvalidArgumentException('Voce non valida.');
    }

    /**
     * Le prenotazioni si legano al movimento (app.booking_payments), come in SessionService::collect(). Mesi e contributo unico
     * non hanno un legame a parte: contano dal movimento stesso (attività, persona, mese), come quelli di ActivityService::collect().
     */
    public function attach(string $key, string $transactionId, string $date): void
    {
        if (preg_match('/^b:([0-9a-f-]{36})$/', $key, $m) === 1) {
            $this->sessions->attachPayment($m[1], $transactionId);

            return;
        }
        if (preg_match('/^(m:[0-9a-f-]{36}:[0-9a-f-]{36}:\d{4}-\d{2}|e:[0-9a-f-]{36}:[0-9a-f-]{36})$/', $key) !== 1) {
            throw new InvalidArgumentException('Voce non valida.');
        }
    }

    public function notEnrolled(string $key): ?string
    {
        if (preg_match('/^m:([0-9a-f-]{36}):([0-9a-f-]{36}):\d{4}-\d{2}$/', $key, $m) !== 1) {
            return null;
        }

        return $this->activities->nameIfNotEnrolled($m[1], $m[2]);
    }

    public function settle(string $key, int $cents, string $accountId, string $date, string $method, bool $anyway = false): ?string
    {
        $pm = PaymentMethod::from($method);
        try {
            if (preg_match('/^m:([0-9a-f-]{36}):([0-9a-f-]{36}):(\d{4}-\d{2})$/', $key, $m) === 1) {
                $inCoins = isset($this->coins->coveredCents($m[1])[$m[2]][$m[3]]);
                $receipt = $this->activities->collect($m[1], $m[2], $accountId, $date, [$m[3]], $cents, $pm, $anyway);
                if ($inCoins) {
                    $this->alreadyPaidInCoins($m[1], $m[2], $m[3], $cents);
                }

                return $receipt;
            }
            if (preg_match('/^e:([0-9a-f-]{36}):([0-9a-f-]{36})$/', $key, $m) === 1) {
                return $this->activities->collect($m[1], $m[2], $accountId, $date, [], $cents, $pm, $anyway);
            }
            if (preg_match('/^b:([0-9a-f-]{36})$/', $key, $m) === 1) {
                return $this->sessions->collect($m[1], $accountId, $date, $cents, $pm, $anyway);
            }
        } catch (ActivityError|LedgerError $e) {
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
        throw new InvalidArgumentException('Voce non valida.');
    }

    /**
     * Pagamento online arrivato per un mese già pagato nella moneta interna (dal plugin, CourseCoins::online_after_coins):
     * il pagamento resta «da controllare» e chi paga il mese riceve un'email.
     */
    private function alreadyPaidInCoins(string $activityId, string $personId, string $month, int $cents): void
    {
        try {
            $a = $this->activities->find($activityId);
            $payer = Enrollment::query()->where('activity_id', $activityId)->where('person_id', $personId)->first()?->monthPayer($month) ?? $personId;
            $row = Enrollment::query()->getConnection()->table('app.people')->where('id', $payer)->first(['first_name', 'email']);
            $p = $row === null ? [] : get_object_vars($row);
            $email = self::str($p['email'] ?? null);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return;
            }
            ['name' => $org, 'area' => $area] = $this->sessions->orgForMail();
            $coin = $this->credits->coinName()->plural;
            Notification::route('mail', $email)->notify(new GroupBookingNotification('Mese già pagato: '.$a->name, 'Ciao '.self::str($p['first_name'] ?? null).',', [
                'il mese '.substr($month, 5, 2).'/'.substr($month, 0, 4).' di «'.$a->name.'» era già pagato in '.$coin.', ma è arrivato anche il pagamento online di '.Money::format($cents).'. Il mese resta pagato una volta sola: la segreteria controlla il pagamento e ti contatta per restituire gli euro.',
            ], $area, $org));
        } catch (Throwable $e) {
            report($e); // l'incasso è registrato: un errore di posta non lo annulla
        }
    }

    /** Corsi a lezioni: « (N lezioni)» accanto al mese, come nel plugin. */
    private static function lessonsText(Activity $a, Enrollment $e, string $month, int $fee): string
    {
        if (! CourseMonths::applies($a)) {
            return '';
        }
        $n = app(CourseMonths::class)->due($a, $e, $month, $fee)['lessons'];

        return ' ('.$n.($n === 1 ? ' lezione)' : ' lezioni)');
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }
}
