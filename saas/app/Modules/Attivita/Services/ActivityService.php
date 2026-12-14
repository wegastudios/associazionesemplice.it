<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\ActivityOccupancy;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Attivita\Contracts\EnrollmentClosed;
use App\Modules\Attivita\Contracts\ResourceChangeConflict;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\SessionBooking;
use App\Modules\Attivita\Rules\ActivityRules;
use App\Modules\Attivita\Rules\CancelPolicy;
use App\Modules\Attivita\Rules\CourseSchedule;
use App\Modules\Attivita\Rules\CourseSlots;
use App\Modules\Attivita\Rules\PaymentCalc;
use App\Modules\Attivita\Rules\Pricing;
use App\Modules\Attivita\Rules\RedDays;
use App\Modules\Attivita\Rules\SessionRules;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Funds;
use App\Modules\Contabilita\Contracts\FundShare;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgFiscal;
use App\Modules\Crediti\Contracts\CoinCoverage;
use App\Modules\Risorse\Contracts\ResourceBookings;
use App\Modules\Risorse\Contracts\ResourceError;
use App\Modules\Soci\Contracts\GroupPeople;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\Suspensions;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * Attività come centri di costo (dall'ActivityService del plugin): corsi ed eventi, iscrizioni registrate dalla
 * segreteria, situazione dei contributi, incassi e spese legati all'attività in prima nota.
 *
 * @phpstan-import-type Summary from PaymentCalc
 */
final readonly class ActivityService implements Activities
{
    private const MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Ledger $ledger,
        private Members $members,
        private ResourceBookings $resources,
        private ActivityOccupancy $occupancy,
        private ActivityVat $vat,
        private OrgFiscal $fiscal,
        private MemberFeeOption $memberFees,
        private TrialService $trials,
        private GroupPeople $groupPeople,
        private CoinCoverage $coins,
    ) {}

    /**
     * Quanto è stato versato per mese da ogni persona: incassi in prima nota più i mesi pagati nella moneta interna.
     *
     * @return array<string, array<string, int>>
     */
    private function paidMap(string $activityId): array
    {
        $paid = $this->settledPayments($activityId);
        foreach ($this->coins->coveredCents($activityId) as $person => $months) {
            foreach ($months as $m => $cents) {
                $paid[$person][$m] = ($paid[$person][$m] ?? 0) + $cents;
            }
        }
        // Scali degli importi a favore (corsi a lezioni): il versato passa dal mese della lezione al mese di rinnovo.
        if ($this->connection()->table('app.lesson_credit_uses')->exists()) {
            foreach (app(LessonCreditService::class)->uses($activityId) as $u) {
                $paid[$u['person_id']][$u['from']] = ($paid[$u['person_id']][$u['from']] ?? 0) - $u['cents'];
                $paid[$u['person_id']][$u['to']] = ($paid[$u['person_id']][$u['to']] ?? 0) + $u['cents'];
            }
        }

        return $paid;
    }

    /**
     * Quanto conta come pagato per persona e mese (di competenza, o del movimento): incassi non stornati più il loro sconto,
     * come il plugin. È la base del dovuto («quanto resta»); per restituire denaro vale solo l'incassato.
     *
     * @return array<string, array<string, int>>
     */
    private function settledPayments(string $activityId): array
    {
        $rows = [];
        foreach ($this->ledger->activityIncomes($activityId) as $r) {
            if ($r['person_id'] !== null) {
                $rows[$r['id']] = [$r['person_id'], $r['month'] ?? substr($r['date'], 0, 7), $r['cents']];
            }
        }
        $settled = $this->ledger->settledAmounts(array_keys($rows));
        $out = [];
        foreach ($rows as $id => [$person, $month, $cents]) {
            $out[$person][$month] = ($out[$person][$month] ?? 0) + ($settled[$id] ?? $cents);
        }

        return $out;
    }

    public function coinMonth(string $activityId, string $personId, string $month): ?array
    {
        $a = Str::isUuid($activityId) ? Activity::query()->find($activityId) : null;
        if (! $a instanceof Activity) {
            return null;
        }
        foreach ($this->coinRows($a, [$personId]) as $r) {
            if ($r['month'] === $month) {
                return $r;
            }
        }

        return null;
    }

    public function coinMonths(array $personIds, string $payerId): array
    {
        $ids = Enrollment::query()->where(static fn ($w) => $w->whereIn('person_id', $personIds)->orWhere('paid_by', $payerId))->distinct()->pluck('activity_id')->all();
        $out = [];
        foreach (Activity::query()->whereIn('id', $ids)->whereNull('archived_at')->whereNotNull('credit_price')->orderBy('name')->get() as $a) {
            foreach ($this->coinRows($a, null) as $r) {
                $mine = in_array($r['person_id'], $personIds, true) ? ($r['payer'] === null || in_array($r['payer'], $personIds, true)) : $r['payer'] === $payerId;
                // Fino al mese in corso, per intero (niente misto con gli euro).
                if ($mine && $r['due'] > 0 && $r['euro_paid'] === 0 && $r['month'] <= now('Europe/Rome')->format('Y-m')) {
                    $out[] = $r;
                }
            }
        }

        return $out;
    }

    /**
     * I mesi (dovuti fino a oggi e futuri dell'anno) di un corso mensile o a lezioni con prezzo in moneta, con quanto è versato in euro.
     *
     * @param  list<string>|null  $personIds  null = tutti gli iscritti
     * @return list<array{activity_id: string, activity: string, person_id: string, person: string, month: string, due: int, euro_paid: int, fee: int, credit_price: int, payer: string|null}>
     */
    private function coinRows(Activity $a, ?array $personIds): array
    {
        if ($a->kind !== ActivityKind::Course || ! in_array($a->billing, [Billing::Monthly, Billing::Lessons], true) || $a->credit_price === null || $a->credit_price < 1) {
            return [];
        }
        $euro = $this->settledPayments($a->id);
        // Un importo a favore scalato su un mese vale come pagato in euro (Q14): quel mese si completa in euro, non in moneta.
        if ($a->billing === Billing::Lessons) {
            foreach (app(LessonCreditService::class)->uses($a->id) as $u) {
                $euro[$u['person_id']][$u['to']] = ($euro[$u['person_id']][$u['to']] ?? 0) + $u['cents'];
            }
        }
        $coins = $this->coins->coveredCents($a->id);
        $enrollments = Enrollment::query()->where('activity_id', $a->id)->get()->keyBy('person_id');
        $out = [];
        foreach ($this->status($a) as $s) {
            $e = $enrollments[$s['person_id']] ?? null;
            if ($e === null || ($personIds !== null && ! in_array($s['person_id'], $personIds, true))) {
                continue;
            }
            $months = $s['summary']['months'];
            // Il mese in corso prima della sua prima lezione non è ancora dovuto ma si può già pagare (in euro si può): vale
            // anche in moneta, con il dovuto previsto del mese.
            $next = $s['summary']['upcoming'];
            if ($next !== null && ! in_array($next['month'], array_column($months, 'month'), true)) {
                $months[] = ['month' => $next['month'], 'due' => $next['fee'], 'paid' => 0, 'state' => 'unpaid', 'missing' => $next['fee']];
            }
            foreach ($months as $m) {
                if (isset($coins[$s['person_id']][$m['month']])) {
                    continue; // già pagato in moneta
                }
                $out[] = ['activity_id' => $a->id, 'activity' => $a->name, 'person_id' => $s['person_id'], 'person' => $s['name'], 'month' => $m['month'],
                    'due' => $m['due'], 'euro_paid' => $euro[$s['person_id']][$m['month']] ?? 0, 'fee' => $s['fee'], 'credit_price' => (int) $a->credit_price,
                    'payer' => $e->monthPayer($m['month'])];
            }
        }

        return $out;
    }

    public function creditPrices(): array
    {
        return array_values(Activity::query()->whereNull('archived_at')->whereNotNull('credit_price')->orderBy('name')->get(['id', 'name', 'credit_price'])
            ->map(static fn (Activity $a): array => ['id' => $a->id, 'name' => $a->name, 'credits' => (int) $a->credit_price])->all());
    }

    public function options(): array
    {
        return array_values(Activity::query()->whereNull('archived_at')->orderByDesc('social_year')->orderBy('name')->get(['id', 'name', 'social_year'])
            ->map(static fn (Activity $a): array => ['id' => $a->id, 'name' => $a->name.' ('.$a->social_year.')'])->all());
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Activity::query()->whereIn('id', $ids)->get(['id', 'name'])->mapWithKeys(static fn (Activity $a): array => [$a->id => $a->name])->all();
    }

    public function withVatCount(): int
    {
        return Activity::query()->whereNull('archived_at')->whereNotNull('vat_rate')->count();
    }

    public function vatRatesInUse(): array
    {
        $rates = [];
        foreach (Activity::query()->where('vat_rate', '>', 0)->distinct()->pluck('vat_rate') as $r) {
            if (is_numeric($r)) {
                $rates[] = (int) $r;
            }
        }
        sort($rates);

        return $rates;
    }

    /**
     * Totali generali dell'anno delle attività, suddivisi per gli anni fiscali che tocca (decisione del 18/11/2026):
     * un blocco per ogni anno fiscale in cui cadono le date dell'anno o i movimenti, ciascuno con i suoi totali.
     * L'etichetta dice solo i mesi dell'anno delle attività che cadono in quell'anno fiscale («set–dic 2025»).
     *
     * @param  list<string>  $activityIds
     * @return list<array{label: string, income: int, expense: int}>
     */
    public function totalsByFiscalYear(string $label, array $activityIds): array
    {
        $span = $this->members->socialYearInfo($label);
        $blocks = $this->ledger->activityTotalsByFiscalYear($activityIds);
        $startMonth = $this->fiscal->startMonth();
        $out = [];
        $seen = [];
        if ($span !== null) {
            $day = new DateTimeImmutable($span['start']);
            while ($day->format('Y-m-d') <= $span['end']) {
                $fy = (int) $day->format('Y') - ((int) $day->format('n') < $startMonth ? 1 : 0);
                $fyStart = new DateTimeImmutable(sprintf('%04d-%02d-01', $fy, $startMonth));
                $fyEnd = $fyStart->modify('+1 year')->modify('-1 day');
                $from = max($day->format('Y-m-d'), $fyStart->format('Y-m-d'));
                $to = min($span['end'], $fyEnd->format('Y-m-d'));
                $row = null;
                foreach ($blocks as $b) {
                    if ($b['starts_on'] <= $to && $b['ends_on'] >= $from) {
                        $row = $b;
                        $seen[$b['year']] = true;
                    }
                }
                $out[] = ['label' => SessionRules::monthsLabel($from, $to), 'income' => $row['income'] ?? 0, 'expense' => $row['expense'] ?? 0];
                $day = $fyEnd->modify('+1 day');
            }
        }
        foreach ($blocks as $b) {
            if (! isset($seen[$b['year']])) {
                $out[] = ['label' => SessionRules::monthsLabel($b['starts_on'], $b['ends_on']), 'income' => $b['income'], 'expense' => $b['expense']];
            }
        }

        return $out;
    }

    /**
     * Attività di un anno delle attività con iscritti ed entrate e uscite.
     *
     * @return list<array{id: string, name: string, kind: string, archived: bool, participants: int, income: int, expense: int}>
     */
    public function forYear(string $label): array
    {
        $activities = Activity::query()->where('social_year', $label)->orderByRaw('archived_at IS NOT NULL')->orderBy('name')->get();
        $ids = array_values($activities->map(static fn (Activity $a): string => $a->id)->all());
        $totals = $this->ledger->activityTotals($ids);
        $participants = [];
        foreach ($this->connection()->table('app.enrollments')->whereIn('activity_id', $ids)->whereNull('end_month')->whereNull('cancelled_at')
            ->groupBy('activity_id')->selectRaw('activity_id, count(*) AS n')->get() as $r) {
            if (is_string($r->activity_id ?? null)) {
                $participants[$r->activity_id] = is_numeric($r->n ?? null) ? (int) $r->n : 0;
            }
        }
        // Eventi con prenotazioni: chi ha almeno una prenotazione attiva.
        foreach ($this->connection()->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->whereIn('s.activity_id', $ids)->where('b.status', 'booked')->whereNull('s.cancelled_at')
            ->groupBy('s.activity_id')->selectRaw('s.activity_id, count(DISTINCT b.person_id) AS n')->get() as $r) {
            if (is_string($r->activity_id ?? null)) {
                $participants[$r->activity_id] = is_numeric($r->n ?? null) ? (int) $r->n : 0;
            }
        }

        return array_values($activities->map(static fn (Activity $a): array => [
            'id' => $a->id,
            'name' => $a->name,
            'kind' => $a->kind->label(),
            'archived' => $a->archived_at !== null,
            'participants' => $participants[$a->id] ?? 0,
            'income' => $totals[$a->id]['income'] ?? 0,
            'expense' => $totals[$a->id]['expense'] ?? 0,
        ])->all());
    }

    /** @return list<string> anni sociali con attività, più quello in corso */
    public function years(): array
    {
        $years = array_values(array_filter(Activity::query()->distinct()->pluck('social_year')->all(), is_string(...)));
        $years[] = $this->members->socialYearLabel();
        $years = array_values(array_unique($years));
        rsort($years);

        return $years;
    }

    public function find(string $id): Activity
    {
        $activity = Str::isUuid($id) ? Activity::query()->find($id) : null;

        return $activity ?? throw new ActivityError('Attività non trovata.');
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ResourceChangeConflict se cambiando la risorsa alcune date future si sovrappongono (e $moveConflicts è falso)
     */
    public function save(?string $id, array $data, bool $moveConflicts = false): Activity
    {
        $activity = $id === null ? new Activity : $this->find($id);
        $data['social_year'] = is_string($data['social_year'] ?? null) ? $data['social_year'] : $this->members->socialYearLabel();
        $yearInfo = $this->members->socialYearInfo($data['social_year']) ?? throw new ActivityError('Anno delle attività non valido.');
        // L'orario non va oltre la fine dell'anno delle attività (piano turni, PR 2): l'anno dopo è un'altra attività.
        foreach (is_array($data['schedule'] ?? null) ? $data['schedule'] : [] as $row) {
            foreach (is_array($row) ? [$row['from'] ?? null, $row['until'] ?? null] : [] as $d) {
                if (is_string($d) && $d > $yearInfo['end']) {
                    throw new ActivityError(self::beyondYear($d, $yearInfo));
                }
            }
        }
        if (in_array($data['kind'] ?? null, [ActivityKind::Event->value, ActivityKind::Recurring->value], true)) {
            $data['billing'] = Billing::Once->value;
        }
        $instructor = is_string($data['instructor_person_id'] ?? null) ? $this->person($data['instructor_person_id']) : null;
        $errors = ActivityRules::validate($data, $instructor === null ? null : MemberType::from($instructor['type']));
        if (is_string($data['instructor_person_id'] ?? null) && $instructor === null) {
            $errors[] = 'Referente non trovato.';
        }
        // Parte per il rimborso del referente (fondi, passo E2): stesse regole e messaggi del plugin.
        if (array_key_exists('fund_mode', $data)) {
            $mode = is_string($data['fund_mode']) && $data['fund_mode'] !== '' ? $data['fund_mode'] : null;
            $value = $mode === null ? null : (is_int($data['fund_value'] ?? null) ? $data['fund_value'] : null);
            $errors = [...$errors, ...FundShare::validate($mode, $value, $instructor !== null)];
            $data['fund_mode'] = $mode;
            $data['fund_value'] = $value;
        }
        // Cambio di referente con il fondo aperto e qualcosa dentro: prima si liquida o si libera (Audit, 30/11/2026).
        $funds = app(Funds::class);
        if (is_string($activity->getKey()) && $funds->enabled() && array_key_exists('instructor_person_id', $data) && $data['instructor_person_id'] !== $activity->instructor_person_id) {
            $open = $funds->openId($activity->id);
            if ($open !== null && $funds->balance($open) > 0) {
                $errors[] = 'Il fondo del referente ha ancora '.Money::format($funds->balance($open)).': liquidalo o liberalo prima di cambiare referente.';
            }
        }
        if ($errors !== []) {
            throw new ActivityError(implode(' ', $errors));
        }
        // Turni degli eventi con prenotazioni (piano turni, PR 4): solo per le attività con prenotazione delle date.
        // Corsi a turno fisso (PR 5): la durata, il modo e i posti per turno; ogni fascia dell'orario dura almeno un turno.
        if (array_key_exists('slot_minutes', $data)) {
            $kind = $data['kind'] ?? null;
            $minutes = is_int($data['slot_minutes']) && in_array($kind, [ActivityKind::Recurring->value, ActivityKind::Course->value], true) ? $data['slot_minutes'] : 0;
            $data['slot_minutes'] = $minutes;
            $data['slot_mode'] = $minutes > 0 ? (($data['slot_mode'] ?? null) === 'single' ? 'single' : 'seats') : null;
            $course = $kind === ActivityKind::Course->value;
            $data['slot_book'] = $course && $minutes > 0 ? (($data['slot_book'] ?? null) === CourseSlots::WEEKLY ? CourseSlots::WEEKLY : CourseSlots::FIXED) : null;
            $data['slot_seats'] = $course && $data['slot_mode'] === 'seats' && is_int($data['slot_seats'] ?? null) ? max(1, min(500, $data['slot_seats'])) : 1;
            if ($course && $minutes > 0) {
                CourseSlots::validate(is_array($data['schedule'] ?? null) ? $data['schedule'] : $activity->schedule, $minutes);
            }
            if ($activity->exists && $course && ($minutes !== $activity->slot_minutes || $data['slot_book'] !== $activity->slot_book) && app(CourseSlotService::class)->inUse($activity->id)) {
                throw new ActivityError('Ci sono turni assegnati o prenotati da oggi in poi: per cambiare la durata o il tipo dei turni toglili prima, oppure crea un nuovo corso con «Riproponi».');
            }
            if ($activity->exists && ! $course && ($minutes !== $activity->slot_minutes || $data['slot_mode'] !== $activity->slot_mode) && $this->bookedFromToday($activity->id)) {
                throw new ActivityError('Ci sono turni prenotati da oggi in poi: la durata e il modo dei turni non cambiano più. Per un\'altra organizzazione usa «Riproponi».');
            }
        }
        // Biglietto QR: solo per gli eventi con prenotazioni (date).
        if (array_key_exists('ticket_qr', $data)) {
            $kind = $data['kind'] ?? ($activity->exists ? $activity->kind->value : null);
            $data['ticket_qr'] = is_string($kind) && ActivityKind::from($kind)->usesSessions() && $data['ticket_qr'] === true;
        }
        // Evento «annullabile» (come il plugin, Rules\CancelPolicy): solo per gli eventi con prenotazioni; termine 24h/48h/7d o vuoto.
        if (array_key_exists('cancellable', $data)) {
            $events = ($data['kind'] ?? ($activity->exists ? $activity->kind->value : null)) === ActivityKind::Recurring->value;
            $data['cancellable'] = $events && $data['cancellable'] === true;
            $policy = $data['cancel_policy'] ?? null;
            $data['cancel_policy'] = $data['cancellable'] && is_string($policy) && CancelPolicy::isValid($policy) ? $policy : null;
        }
        $resourceId = null;
        if (array_key_exists('resource_id', $data) || array_key_exists('no_resource', $data)) {
            $resourceId = is_string($data['resource_id'] ?? null) && $data['resource_id'] !== '' ? $data['resource_id'] : null;
            $data['resource_id'] = $resourceId;
            $data['no_resource'] = $resourceId === null && ($data['no_resource'] ?? false) === true;
            if ($resourceId !== null && ! isset($this->resources->names([$resourceId])[$resourceId])) {
                throw new ActivityError('Risorsa non trovata.');
            }
        }
        $before = is_string($activity->getOriginal('red_periods')) ? $activity->getOriginal('red_periods') : '';
        $billingBefore = $activity->exists ? $activity->getOriginal('billing') : null;
        $activity->fill(array_intersect_key($data, array_flip(array_diff($activity->getFillable(), ['resource_block', 'resource_block_label', 'red_periods']))));
        // «Nessuna lezione nei giorni festivi e di chiusura»: vale da oggi (le date passate non cambiano). Solo per i corsi.
        if (array_key_exists('red_days', $data)) {
            $on = $activity->kind === ActivityKind::Course && $data['red_days'] === true;
            $activity->red_days = $on;
            $activity->red_periods = RedDays::periodsAfter($before, $on, now('Europe/Rome')->toDateString());
        }
        // A lezioni effettive: servono i giorni delle lezioni, e con incassi sul corso il modo di pagare non cambia più.
        if ($activity->kind === ActivityKind::Course && $activity->billing === Billing::Lessons && $activity->weekdays === []) {
            throw new ActivityError('Per pagare a lezioni effettive servono i giorni delle lezioni: aggiungili in «Quando».');
        }
        $was = $billingBefore instanceof Billing ? $billingBefore : (is_string($billingBefore) ? Billing::tryFrom($billingBefore) : null);
        if ($was !== null && $was !== $activity->billing && ($was === Billing::Lessons || $activity->billing === Billing::Lessons)
            && $this->ledger->activityIncomes($activity->id) !== []) { // anche se poi restituiti: gli storni non tolgono gli incassi
            throw new ActivityError('Ci sono già incassi su questo corso: per passare a un costo a lezioni (o toglierlo) archivia questo corso e creane uno nuovo.');
        }
        $this->applyBlock($activity, $data);

        return $this->connection()->transaction(function () use ($activity, $resourceId, $moveConflicts, $id): Activity {
            $plan = null;
            if ($id !== null && $resourceId !== null && $activity->isDirty('resource_id')) {
                $plan = $this->settleResourceChange($activity, $activity->getOriginal('resource_id'), $resourceId, $moveConflicts);
            } elseif ($resourceId !== null && ($id === null || $activity->isDirty(['kind', 'weekdays', 'starts_on', 'ends_on']))) {
                $this->assertCourseFree($activity);
            }
            $blockChanged = $activity->isDirty(['resource_block', 'resource_id']);
            $activity->save();
            if ($plan !== null) {
                // Prima l'attività lascia la risorsa di prima, poi ci passano gli elementi in conflitto: tutto o niente.
                $this->swapOntoOldResource($plan);
            }
            if ($activity->resource_block !== null) {
                // Il nome è uguale per tutto il blocco. Il controllo viene dopo il salvataggio: le date di questa attività entrano nel periodo.
                Activity::query()->where('resource_block', $activity->resource_block)->where('id', '<>', $activity->id)->update(['resource_block_label' => $activity->resource_block_label]);
                if ($blockChanged) {
                    $this->assertBlockFits($activity);
                }
            }

            return $activity;
        });
    }

    /**
     * Il blocco della risorsa per una manifestazione, dal modulo: $data['block_on'] con, per condividerlo, 'block_with'
     * (l'identificativo di un blocco della stessa risorsa) e 'block_name'. Senza 'block_on' il blocco resta com'è, salvo
     * cambiare risorsa, tipo o «occupa solo se prenotata»: allora cade (il blocco vale per una risorsa e per le date fisse).
     *
     * @param  array<string, mixed>  $data
     */
    private function applyBlock(Activity $activity, array $data): void
    {
        $on = array_key_exists('block_on', $data) ? $data['block_on'] === true : null;
        if ($on === true) {
            if ($activity->kind !== ActivityKind::Recurring || $activity->resource_id === null || $activity->occupy_on_booking) {
                throw new ActivityError('Il blocco della risorsa vale per gli eventi con prenotazioni che hanno una risorsa e non usano «Occupa la risorsa solo se prenotata».');
            }
            $with = is_string($data['block_with'] ?? null) ? trim($data['block_with']) : '';
            $name = is_string($data['block_name'] ?? null) ? mb_substr(trim($data['block_name']), 0, 120) : '';
            if ($with !== '') {
                $label = Activity::query()->where('resource_block', $with)->where('resource_id', $activity->resource_id)->whereNull('archived_at')->value('resource_block_label');
                if ($label === null && ! Activity::query()->where('resource_block', $with)->where('resource_id', $activity->resource_id)->exists()) {
                    throw new ActivityError('Blocco non trovato su questa risorsa: scegli un altro o «Nessuno: blocco nuovo».');
                }
                $activity->resource_block = $with;
                $activity->resource_block_label = $name !== '' ? $name : (is_string($label) ? $label : '');
            } else {
                $activity->resource_block = 'b'.bin2hex(random_bytes(4));
                $activity->resource_block_label = $name;
            }

            return;
        }
        $drops = $on === false || $activity->isDirty(['resource_id', 'occupy_on_booking', 'kind']);
        if ($activity->resource_block !== null && $drops) {
            $activity->resource_block = null;
            $activity->resource_block_label = null;
        }
    }

    /**
     * Il periodo di tempo tenuto occupato dal blocco dell'attività («Y-m-d H:i:s» inizio e fine), se c'è.
     *
     * @return array{from: string, to: string}|null
     */
    public function blockPeriod(Activity $activity): ?array
    {
        if ($activity->resource_block === null || $activity->resource_id === null) {
            return null;
        }

        return $this->occupancy->blockSpan($activity->resource_id, $activity->resource_block);
    }

    /**
     * Il blocco dell'attività, con le finestre $extra («Y-m-d H:i:s» inizio e fine) non ancora salvate e senza la data
     * $exceptSessionId, dura al massimo 31 giorni e la risorsa è libera in tutto il periodo? Altrimenti rifiuta, dicendo con chi c'è il conflitto.
     *
     * @param  list<array{0: string, 1: string}>  $extra
     */
    public function assertBlockFits(Activity $activity, array $extra = [], ?string $exceptSessionId = null): void
    {
        if ($activity->resource_block === null || $activity->resource_id === null) {
            return;
        }
        $span = $this->occupancy->blockSpan($activity->resource_id, $activity->resource_block, $extra, $exceptSessionId);
        if ($span === null) {
            return;
        }
        $days = SessionRules::blockDays($span['from'], $span['to']);
        if ($days > SessionRules::MAX_BLOCK_DAYS) {
            throw new ActivityError('Il blocco durerebbe '.$days.' giorni: al massimo '.SessionRules::MAX_BLOCK_DAYS.'. Togli la spunta o separa gli eventi.');
        }
        $what = $this->resources->busy($activity->resource_id, $span['from'], $span['to'])[0]['label'] ?? null;
        $what = $what !== null ? 'già '.$what : null;
        if ($what === null) {
            $other = $this->occupancy->busy($activity->resource_id, $span['from'], $span['to'], null, null, $activity->resource_block)[0]['label'] ?? null;
            $what = $other !== null ? 'già l\'attività «'.$other.'»' : null;
        }
        if ($what !== null) {
            $name = $this->resources->names([$activity->resource_id])[$activity->resource_id] ?? 'La risorsa';
            throw new ActivityError($name.' è occupata '.SessionRules::blockLabel($span['from'], $span['to']).': c\'è '.$what.'.');
        }
    }

    /**
     * I blocchi già creati sulle risorse, per scegliere con quale condividere il blocco: risorsa => identificativo e nome.
     *
     * @return array<string, list<array{key: string, label: string}>>
     */
    public function blocksByResource(): array
    {
        $out = [];
        foreach (Activity::query()->whereNotNull('resource_block')->whereNotNull('resource_id')->whereNull('archived_at')
            ->selectRaw('resource_id, resource_block, max(resource_block_label) AS label')->groupBy('resource_id', 'resource_block')->orderByRaw('max(resource_block_label)')->get() as $r) {
            $label = $r->getAttribute('label');
            $out[(string) $r->resource_id][] = ['key' => (string) $r->resource_block, 'label' => is_string($label) && $label !== '' ? $label : 'Blocco senza nome'];
        }

        return $out;
    }

    /**
     * Gli intervalli futuri in cui l'attività occupa la sua risorsa: le sue date (senza orari = giorno intero; con «occupa
     * solo se prenotata» solo quelle prenotate) e, per un corso, i giorni delle lezioni (giorno intero).
     *
     * @return list<array{0: string, 1: string, 2: string}> inizio, fine e come si legge nei messaggi
     */
    private function occupiedSlots(Activity $activity): array
    {
        $today = now()->toDateString();
        $out = [];
        if ($activity->resource_block !== null && $activity->resource_id !== null && ! $activity->occupy_on_booking) {
            // Un evento in un blocco occupa il periodo intero del blocco: le sue date più quelle degli eventi collegati.
            $own = [];
            if ($activity->id !== null) {
                foreach (ActivitySession::query()->where('activity_id', $activity->id)->whereNull('cancelled_at')->get() as $s) {
                    $own[] = SessionRules::slot($s->session_date->format('Y-m-d'), $s->start_time, $s->end_time, $s->end_date?->format('Y-m-d'));
                }
            }
            $span = $this->occupancy->blockSpan($activity->resource_id, $activity->resource_block, $own);
            if ($span !== null && substr($span['to'], 0, 10) >= $today) {
                $out[] = [$span['from'], $span['to'], 'blocco '.SessionRules::blockLabel($span['from'], $span['to'])];
            }
        } elseif ($activity->id !== null) {
            $sessions = ActivitySession::query()->where('activity_id', $activity->id)->whereNull('cancelled_at')->whereRaw('coalesce(end_date, session_date) >= ?', [$today])
                ->orderBy('session_date')->orderBy('start_time')->get();
            foreach ($sessions as $s) {
                if ($activity->occupy_on_booking && ! SessionBooking::query()->where('session_id', $s->id)->where('status', 'booked')->exists()) {
                    continue;
                }
                $day = $s->session_date->format('Y-m-d');
                $last = $s->end_date?->format('Y-m-d');
                [$from, $to] = SessionRules::slot($day, $s->start_time, $s->end_time, $last);
                $out[] = [$from, $to, date('d/m/Y', (int) strtotime($day)).($last !== null ? '–'.date('d/m/Y', (int) strtotime($last)) : ($s->start_time === null ? ' (giorno intero)' : ' '.$s->start_time))];
            }
        }
        if ($activity->kind === ActivityKind::Course) {
            $days = $activity->weekdays === [] || $activity->starts_on === null ? []
                : LessonCalendar::dates($activity, $activity->starts_on->format('Y-m-d'), $activity->ends_on?->format('Y-m-d'), $today, date('Y-m-d', (int) strtotime($today.' +370 days')));
            foreach ($days as $day) {
                [$from, $to] = SessionRules::slot($day, null, null);
                $out[] = [$from, $to, date('d/m/Y', (int) strtotime($day)).' (giorno intero)'];
            }
        }

        return $out;
    }

    /** Un corso senza orari occupa la risorsa nei giorni delle sue lezioni: si rifiuta se è già occupata. */
    private function assertCourseFree(Activity $activity): void
    {
        if ($activity->kind !== ActivityKind::Course || $activity->resource_id === null) {
            return;
        }
        $found = [];
        foreach ($this->occupiedSlots($activity) as [$from, $to, $when]) {
            $busy = $this->resources->busy($activity->resource_id, $from, $to)[0]['label'] ?? null;
            $busy ??= ($o = $this->occupancy->busy($activity->resource_id, $from, $to, null, $activity->id)[0] ?? null) === null ? null : 'l\'attività «'.$o['label'].'»';
            if ($busy !== null) {
                $found[] = $when.': c\'è '.$busy;
            }
            if (count($found) >= 5) {
                break;
            }
        }
        if ($found !== []) {
            throw new ActivityError('La risorsa è già occupata nei giorni delle lezioni: '.implode('; ', $found).'.');
        }
    }

    /**
     * Cambiando risorsa si ricontrollano le date future (e i giorni delle lezioni di un corso): se sulla nuova risorsa c'è
     * già qualcosa si segnala (ResourceChangeConflict). Con $move si prepara lo scambio: le prenotazioni dei soci in
     * conflitto e le altre attività (per intero, la risorsa è per attività) passano sulla risorsa che si libera. I blocchi
     * di risorsa non si spostano. Si guarda e si sposta solo il futuro: le prenotazioni passate restano dove sono.
     *
     * @return array{old: string, reservations: array<string, array{0: string, 1: string}>, activities: list<string>}|null
     */
    private function settleResourceChange(Activity $activity, mixed $oldId, string $newId, bool $move): ?array
    {
        $old = is_string($oldId) && $oldId !== '' ? $oldId : null;
        $texts = [];
        $reservations = [];
        $activities = [];
        $blocked = false;
        foreach ($this->occupiedSlots($activity) as [$from, $to, $when]) {
            foreach ($this->resources->busy($newId, $from, $to) as $r) {
                $texts[] = $when.': c\'è '.$r['label'];
                if ($r['kind'] === 'block') {
                    $blocked = true;
                } else {
                    $reservations[$r['id']] = [$r['from'], $r['to'] ?? '9999-12-31 00:00:00'];
                }
            }
            foreach ($this->occupancy->busy($newId, $from, $to) as $o) {
                $texts[] = $when.': c\'è l\'attività «'.$o['label'].'»';
                $activities[$o['activity_id']] = $o['activity_id'];
            }
        }
        if ($texts === []) {
            return null;
        }
        if (! $move) {
            throw new ResourceChangeConflict($texts, ! $blocked && $old !== null);
        }
        if ($blocked || $old === null) {
            throw new ActivityError('Non si possono spostare: '.implode('; ', $texts).'.');
        }

        return ['old' => $old, 'reservations' => $reservations, 'activities' => array_values($activities)];
    }

    /**
     * Sposta sulla risorsa di prima le prenotazioni e le attività in conflitto (già ricontrollate sulla nuova risorsa).
     * Se anche lì c'è un conflitto, lancia: la transazione annulla tutto.
     *
     * @param  array{old: string, reservations: array<string, array{0: string, 1: string}>, activities: list<string>}  $plan
     */
    private function swapOntoOldResource(array $plan): void
    {
        $old = $plan['old'];
        foreach ($plan['reservations'] as [$from, $to]) {
            $other = $this->occupancy->busy($old, $from, $to)[0]['label'] ?? null;
            if ($other !== null) {
                throw new ActivityError('Sulla risorsa di prima c\'è già l\'attività «'.$other.'»: non è stato spostato niente.');
            }
        }
        try {
            $this->resources->move(array_keys($plan['reservations']), $old);
        } catch (ResourceError $e) {
            throw new ActivityError($e->getMessage());
        }
        foreach ($plan['activities'] as $activityId) {
            $moved = $this->find($activityId);
            foreach ($this->occupiedSlots($moved) as [$from, $to, $when]) {
                $busy = $this->resources->busy($old, $from, $to)[0]['label'] ?? null;
                $busy ??= ($o = $this->occupancy->busy($old, $from, $to, null, $moved->id)[0] ?? null) === null ? null : 'l\'attività «'.$o['label'].'»';
                if ($busy !== null) {
                    throw new ActivityError('«'.$moved->name.'» non si sposta: '.$when.' sulla risorsa di prima c\'è già '.$busy.'. Non è stato spostato niente.');
                }
            }
            $moved->resource_id = $old;
            $moved->no_resource = false;
            $moved->save();
        }
    }

    public function archive(string $id, bool $archived): void
    {
        $activity = $this->find($id);
        $activity->archived_at = $archived ? now()->toImmutable() : null;
        $activity->save();
    }

    /** Iscrive (o riattiva): per un corso i contributi sono dovuti da $startMonth, per un evento dalla sua data. */
    public function enroll(string $activityId, string $personId, ?string $startMonth = null): Enrollment
    {
        $activity = $this->find($activityId);
        if ($activity->archived_at !== null) {
            throw new ActivityError('L\'attività è archiviata.');
        }
        if ($activity->kind->usesSessions()) {
            throw new ActivityError('A un evento con prenotazioni ci si prenota alle singole date.');
        }
        $person = $this->person($personId) ?? throw new ActivityError('Persona non trovata.');
        if ($person['type'] === MemberType::Guardian->value) {
            throw new ActivityError('Un genitore o tutore non socio non partecipa alle attività: iscrivi il minore.');
        }
        if (app(Suspensions::class)->isSuspended($personId)) {
            throw new ActivityError('Il socio è sospeso: riattivalo dalla sua scheda prima di iscriverlo.');
        }
        $year = $this->year($activity);
        $start = $activity->kind === ActivityKind::Event
            ? ($activity->firstMonth() ?? $year['months'][0])
            : ($startMonth ?? $this->defaultStart($activity, $year['months']));
        if (! in_array($start, $year['months'], true)) {
            throw new ActivityError('Il mese di inizio non è nell\'anno delle attività '.$activity->social_year.'.');
        }

        // Anche un'iscrizione cancellata (R2): la stessa persona che si iscrive di nuovo la riattiva (una riga per persona).
        $enrollment = Enrollment::query()->withoutGlobalScope(Enrollment::NOT_CANCELLED)->where('activity_id', $activity->id)->where('person_id', $person['id'])->first();
        if ($enrollment !== null && $enrollment->end_month === null && $enrollment->cancelled_at === null) {
            throw new ActivityError($person['name'].' è già tra gli iscritti.');
        }
        $enrollment ??= new Enrollment(['activity_id' => $activity->id, 'person_id' => $person['id']]);
        // Primo mese in proporzione (corsi mensili che lo prevedono): dal giorno della prova fatta nel mese, altrimenti da oggi
        // se si parte dal mese in corso. Si fissa adesso; una riattivazione ricalcola dal mese da cui riparte.
        $fields = $activity->kind === ActivityKind::Course ? $this->trials->enrollmentFields($activity, $person['id'], $start) : ['trial_from' => null, 'trial_left' => null, 'trial_total' => null];
        if ($fields['trial_from'] !== null) {
            // Già versato per quel mese (iscrizione riattivata): il dovuto non scende sotto il versato.
            $fee = $this->vat->gross($activity, Pricing::feeFor($activity->fee_cents, $activity->guest_fee_cents, $person['type'] === MemberType::Guest->value));
            $paid = $this->paidMap($activity->id)[$person['id']][substr($fields['trial_from'], 0, 7)] ?? 0;
            $fields = TrialService::atLeastPaid($activity, $fields, $fee, $paid);
        }
        // Iscrizione ricominciata: i mesi sono di nuovo della persona (chi aveva iscritto un altro socio non paga più).
        $enrollment->cancelled_at = null;
        $enrollment->fill(['start_month' => $start, 'end_month' => null, 'paid_by' => null, 'paid_by_until' => null] + $fields)->save();

        return $enrollment;
    }

    /**
     * Iscrizione con il turno fisso scelto (corsi a turni, PR 5): il turno vale dal primo giorno del primo mese dovuto (o da
     * oggi). Tutto o niente: se il turno è occupato l'iscrizione non si fa.
     */
    public function enrollWithSlot(string $activityId, string $personId, ?string $startMonth, string $slot, ?string $userId = null): Enrollment
    {
        $pick = CourseSlots::parse($slot) ?? throw new ActivityError('Scegli uno dei turni del corso.');

        return $this->connection()->transaction(function () use ($activityId, $personId, $startMonth, $pick, $userId): Enrollment {
            $e = $this->enroll($activityId, $personId, $startMonth);
            app(CourseSlotService::class)->assign($this->find($activityId), $e->person_id, $pick[0], $pick[1],
                CourseSlots::enrollFrom($e->start_month, now('Europe/Rome')->toDateString()), null, null, $userId);

            return $e;
        });
    }

    /** Chi ha iscritto un altro socio adulto ne paga i mesi fino a $until compreso (dal plugin, set_month_payer). */
    public function setMonthPayer(string $activityId, string $personId, string $payerId, string $until): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $until) !== 1 || $payerId === $personId) {
            throw new ActivityError('Mese non valido.');
        }
        Enrollment::query()->where('activity_id', $activityId)->where('person_id', $personId)->whereNull('end_month')
            ->update(['paid_by' => $payerId, 'paid_by_until' => $until]);
    }

    /**
     * Le iscrizioni attive di altri soci di cui $payerId paga qualche mese (dal plugin, enrollments_paid_by).
     *
     * @return list<Enrollment>
     */
    public function paidBy(string $payerId): array
    {
        return array_values(Enrollment::query()->where('paid_by', $payerId)->where('person_id', '<>', $payerId)->whereNotNull('paid_by_until')->get()->all());
    }

    /** «socio con tessera n. X» per chi paga al posto di un altro socio (nelle causali e nelle voci di chi paga). */
    public function otherMemberLabel(string $personId): string
    {
        $card = $this->groupPeople->cardOf($personId);

        return $card === null ? ($this->person($personId)['name'] ?? 'altro partecipante') : 'socio con tessera n. '.$card;
    }

    /** Chiude l'iscrizione: per un corso $lastMonth è l'ultimo mese dovuto. I pagamenti restano registrati. */
    public function unenroll(string $activityId, string $personId, ?string $lastMonth = null): void
    {
        $activity = $this->find($activityId);
        $enrollment = Enrollment::query()->where('activity_id', $activity->id)->where('person_id', $personId)->whereNull('end_month')->first()
            ?? throw new ActivityError('Iscrizione non trovata.');
        $last = $activity->kind === ActivityKind::Event ? $enrollment->start_month : ($lastMonth ?? now()->format('Y-m'));
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $last) !== 1) {
            throw new ActivityError('Mese non valido.');
        }
        $enrollment->end_month = max($last, $enrollment->start_month);
        $enrollment->save();
        // Il turno torna libero dal mese dopo l'ultimo dovuto (come il plugin).
        app(CourseSlotService::class)->release($activity->id, $enrollment->person_id, date('Y-m-d', (int) strtotime($enrollment->end_month.'-01 12:00:00 UTC +1 month')));
        // Chi aveva pagato in anticipo i mesi dopo (per esempio nella moneta interna) va rimborsato.
        Event::dispatch(new EnrollmentClosed($activity->id, $enrollment->person_id, $enrollment->end_month));
    }

    /**
     * La variante del contributo (uno dei listini del corso) e la nota libera di un'iscrizione: la sceglie la segreteria;
     * senza variante l'iscritto paga la quota base (come il plugin). Il modello registra il cambio nel registro.
     */
    public function setEnrollmentPrice(string $activityId, string $personId, ?string $priceList, ?string $note): void
    {
        $activity = $this->find($activityId);
        if ($activity->kind !== ActivityKind::Course) {
            throw new ActivityError('Le varianti del contributo valgono per i corsi.');
        }
        $key = $priceList === null || trim($priceList) === '' ? null : trim($priceList);
        if ($key !== null && SessionRules::findList($activity->price_lists, $key) === null) {
            throw new ActivityError('Variante del contributo non trovata: controlla le varianti del corso.');
        }
        $enrollment = Enrollment::query()->where('activity_id', $activity->id)->where('person_id', $personId)->first()
            ?? throw new ActivityError('Iscrizione non trovata.');
        $note = $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 190);
        $enrollment->fill(['price_list' => $key, 'fee_note' => $note])->save();
    }

    /**
     * Iscritti con la situazione dei contributi, attivi per primi. Con $withDeleted anche le persone eliminate: serve solo a
     * chiudere quello che resta loro a favore, anche dalla rete di sicurezza notturna, che le trova già eliminate.
     *
     * @return list<array{person_id: string, name: string, type: string, start_month: string, end_month: string|null, active: bool, fee: int, summary: Summary, price_list: string|null, variant: string|null, fee_note: string|null}>
     */
    public function status(Activity $activity, bool $withDeleted = false): array
    {
        $enrollments = Enrollment::query()->where('activity_id', $activity->id)->get();
        $people = $this->people(array_values($enrollments->map(static fn (Enrollment $e): string => $e->person_id)->all()), $withDeleted);
        $paid = $this->paidMap($activity->id);
        $out = [];
        foreach ($enrollments as $e) {
            $p = $people[$e->person_id] ?? null;
            if ($p === null) {
                continue;
            }
            $fee = $this->vat->gross($activity, Pricing::feeFor($activity->fee_cents, $activity->guest_fee_cents, $p['type'] === MemberType::Guest->value));
            // Variante del contributo scelta dalla segreteria (come il plugin): vale per soci e ospiti.
            $variant = $activity->kind === ActivityKind::Course && $e->price_list !== null ? SessionRules::findList($activity->price_lists, $e->price_list) : null;
            if ($variant !== null) {
                $fee = $this->vat->gross($activity, $variant['cents']);
            }
            $out[] = [
                'person_id' => $e->person_id,
                'name' => $p['name'],
                'type' => MemberType::from($p['type'])->label(),
                'start_month' => $e->start_month,
                'end_month' => $e->end_month,
                'active' => $e->end_month === null,
                'fee' => $fee,
                'summary' => $this->summary($activity, $e, $fee, $paid[$e->person_id] ?? []),
                'price_list' => $variant === null ? null : $variant['key'],
                'variant' => $variant === null ? null : $variant['label'],
                'fee_note' => $e->fee_note,
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['active'] ? 0 : 1, mb_strtolower($a['name'])] <=> [$b['active'] ? 0 : 1, mb_strtolower($b['name'])]);

        return $out;
    }

    /**
     * Incassa il contributo in prima nota (con ricevuta), legato all'attività e alla persona. Per un corso a mesi una
     * voce per mese; altrimenti una voce sola. Senza importo vale il contributo della persona (o quanto manca).
     *
     * @param  list<string>  $months
     * @return string|null il numero di ricevuta
     */
    public function collect(string $activityId, string $personId, string $accountId, string $date, array $months, ?int $amountCents = null, ?PaymentMethod $method = null, bool $anyway = false): ?string
    {
        return $this->connection()->transaction(fn (): ?string => $this->collectLocked($activityId, $personId, $accountId, $date, $months, $amountCents, $method, $anyway));
    }

    /**
     * Con l'attività bloccata si ricalcola quanto manca: due incassi insieme sulla stessa voce non passano entrambi, e un
     * importo oltre il residuo del mese (o della quota) si rifiuta.
     *
     * @param  list<string>  $months
     */
    private function collectLocked(string $activityId, string $personId, string $accountId, string $date, array $months, ?int $amountCents, ?PaymentMethod $method, bool $anyway): ?string
    {
        $activity = $this->find($activityId);
        $row = $this->lockedRow($activity, $personId, $months);
        if ($row === null) {
            // Pagamento online già incassato da chi non risulta più iscritto: i soldi si registrano comunque sul contributo del corso.
            if ($anyway && $months !== [] && $activity->kind === ActivityKind::Course && $activity->billing !== Billing::Once && $amountCents !== null && $amountCents > 0) {
                return $this->collectUnenrolled($activity, $personId, $accountId, $date, $months, $amountCents, $method);
            }
            throw new ActivityError('La persona non è iscritta a questa attività.');
        }
        $fee = $this->ledger->categoryFor(CategoryKind::ActivityFee) ?? throw new ActivityError('Manca la voce «Contributo attività / corso» in prima nota.');
        // Opzione fiscale (spenta di default): il contributo di un socio si incassa come erogazione liberale, senza IVA.
        ['category' => $category, 'donation' => $donation] = $this->memberFees->category($fee, $this->person($personId)['type'] ?? '');
        $vatRate = $donation ? null : $this->vat->rate($activity);

        $lines = [];
        $payer = null;
        $for = '';
        if ($activity->kind === ActivityKind::Course && $activity->billing !== Billing::Once) {
            $year = $this->year($activity);
            $months = array_values(array_unique($months));
            if ($months === []) {
                throw new ActivityError('Scegli almeno un mese.');
            }
            // Mesi pagati da chi ha iscritto un altro socio: l'incasso resta della persona, la ricevuta è di chi paga.
            $enrollment = Enrollment::query()->where('activity_id', $activity->id)->where('person_id', $personId)->first();
            $payers = array_values(array_unique(array_map(static fn (string $m): string => $enrollment?->monthPayer($m) ?? '', $months)));
            if (count($payers) > 1) {
                throw new ActivityError('Il primo mese è a carico di chi ha fatto l\'iscrizione: incassalo a parte.');
            }
            if ($payers[0] !== '') {
                $payer = $payers[0];
                $for = ' — per '.$this->otherMemberLabel($personId);
            }
            $byMonth = $this->paidMap($activity->id)[$personId] ?? [];
            foreach ($months as $m) {
                if (! in_array($m, $year['months'], true)) {
                    throw new ActivityError('Il mese '.(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) === 1 ? self::monthLabel($m) : $m).' è fuori dall\'anno di questa attività.');
                }
                // Senza importo si incassa proprio quanto manca: nei corsi a lezioni la quota base è il prezzo di UNA lezione.
                $left = self::monthLeft($row, $byMonth, $m);
                $cents = $amountCents ?? $left;
                if ($cents <= 0) {
                    throw new ActivityError($amountCents === null ? self::monthLabel($m).' risulta già pagato.' : 'Indica l\'importo.');
                }
                if (! $anyway && $cents > $left) {
                    throw new ActivityError($left <= 0 ? self::monthLabel($m).' risulta già pagato.' : 'Per '.self::monthLabel($m).' mancano '.Money::format($left).': l\'importo è troppo alto.');
                }
                $lines[] = new IncomeLine($category, $cents, MemberFeeOption::description($donation, $activity->kind, $activity->name, self::monthLabel($m)).$for, $m, $vatRate);
            }
        } else {
            $left = self::onceLeft($row);
            $cents = $amountCents ?? $left;
            if ($cents <= 0) {
                throw new ActivityError('Non c\'è niente da incassare: indica l\'importo.');
            }
            if (! $anyway && $cents > $left) {
                throw new ActivityError($left <= 0 ? 'Questa iscrizione risulta già pagata.' : 'L\'importo supera quanto manca da incassare ('.Money::format($left).').');
            }
            $lines[] = new IncomeLine($category, $cents, MemberFeeOption::description($donation, $activity->kind, $activity->name), $row['start_month'], $vatRate);
        }

        return $this->ledger->recordIncome(new Income($date, $accountId, $lines, $method, $personId, true, null, $activity->id, true, $payer))['receipt'];
    }

    /**
     * La riga d'incasso di un contributo per la cassa della segreteria (PayableDues::line): un mese di corso ($month) o il
     * contributo unico (senza mese). Stessi controlli di collect(), con l'attività bloccata nella transazione della cassa:
     * «non oltre il dovuto» conta anche lo sconto, come assert_within_due del plugin. Non registra niente. Mesi e contributo
     * unico non hanno un collegamento a parte: il movimento porta attività, persona e mese, come quelli di collect().
     *
     * @return array{category_id: string, person_id: string, activity_id: string, competence_month: string, description: string, vat_rate: int|null}
     */
    public function dueLine(string $activityId, string $personId, ?string $month, int $cents, int $discountCents): array
    {
        if ($cents < 0 || $discountCents < 0 || $cents + $discountCents <= 0) {
            throw new ActivityError('Indica l\'importo.');
        }
        $activity = $this->find($activityId);
        $monthly = $activity->kind === ActivityKind::Course && $activity->billing !== Billing::Once;
        if ($monthly !== ($month !== null)) {
            throw new ActivityError('Voce non valida.');
        }
        $row = $this->lockedRow($activity, $personId, $month === null ? [] : [$month]);
        if ($row === null) {
            throw new ActivityError('La persona non è iscritta a questa attività.');
        }
        $fee = $this->ledger->categoryFor(CategoryKind::ActivityFee) ?? throw new ActivityError('Manca la voce «Contributo attività / corso» in prima nota.');
        // Opzione fiscale (spenta di default): il contributo di un socio si incassa come erogazione liberale.
        ['category' => $category, 'donation' => $donation] = $this->memberFees->category($fee, $this->person($personId)['type'] ?? '');
        $total = $cents + $discountCents;
        if ($month === null) {
            $left = self::onceLeft($row);
            if ($total > $left) {
                throw new ActivityError($left <= 0 ? 'Questa iscrizione risulta già pagata.' : 'L\'importo supera quanto manca da incassare ('.Money::format($left).').');
            }

            return ['category_id' => $category, 'person_id' => $personId, 'activity_id' => $activity->id, 'competence_month' => $row['start_month'],
                'description' => MemberFeeOption::description($donation, $activity->kind, $activity->name), 'vat_rate' => $donation ? null : $this->vat->rate($activity)];
        }
        if (! in_array($month, $this->year($activity)['months'], true)) {
            throw new ActivityError('Il mese '.(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? self::monthLabel($month) : $month).' è fuori dall\'anno di questa attività.');
        }
        $left = self::monthLeft($row, $this->paidMap($activity->id)[$personId] ?? [], $month);
        if ($total > $left) {
            throw new ActivityError($left <= 0 ? self::monthLabel($month).' risulta già pagato.' : 'Per '.self::monthLabel($month).' mancano '.Money::format($left).': l\'importo è troppo alto.');
        }
        // Mese pagato da chi ha iscritto un altro socio: la voce dice per chi, come in collect().
        $payer = Enrollment::query()->where('activity_id', $activity->id)->where('person_id', $personId)->first()?->monthPayer($month);
        $for = $payer !== null ? ' — per '.$this->otherMemberLabel($personId) : '';

        return ['category_id' => $category, 'person_id' => $personId, 'activity_id' => $activity->id, 'competence_month' => $month,
            'description' => MemberFeeOption::description($donation, $activity->kind, $activity->name, self::monthLabel($month)).$for, 'vat_rate' => $donation ? null : $this->vat->rate($activity)];
    }

    /**
     * Blocca l'attività fino alla fine della transazione e restituisce la riga della persona dalla situazione dei contributi
     * (null se non è iscritta). Nei corsi a lezioni prima scala l'importo a favore sui mesi indicati (passo C5).
     *
     * @param  list<string>  $months
     * @return array{person_id: string, name: string, type: string, start_month: string, end_month: string|null, active: bool, fee: int, summary: Summary, price_list: string|null, variant: string|null, fee_note: string|null}|null
     */
    private function lockedRow(Activity $activity, string $personId, array $months): ?array
    {
        Activity::query()->whereKey($activity->id)->lockForUpdate()->value('id');
        if (CourseMonths::applies($activity)) {
            foreach (array_values(array_unique($months)) as $m) {
                app(LessonCreditService::class)->applyToMonth($activity, $personId, $m);
            }
        }
        $row = null;
        foreach ($this->status($activity) as $s) {
            if ($s['person_id'] === $personId) {
                $row = $s;
            }
        }

        return $row;
    }

    /**
     * Quanto manca per un mese di corso: dal riepilogo (mesi dovuti), dal mese in arrivo (prima della sua prima lezione),
     * oppure la quota base.
     *
     * @param  array{fee: int, summary: Summary}  $row
     * @param  array<string, int>  $byMonth  pagato per mese (incassato più sconto)
     */
    private static function monthLeft(array $row, array $byMonth, string $month): int
    {
        $left = null;
        foreach ($row['summary']['months'] as $x) {
            if ($x['month'] === $month) {
                $left = $x['missing'];
            }
        }
        $next = $row['summary']['upcoming'];
        if ($left === null && $next !== null && $next['month'] === $month) {
            $left = Pricing::remaining($next['fee'], $byMonth[$month] ?? 0);
        }

        return $left ?? Pricing::remaining($row['fee'], $byMonth[$month] ?? 0);
    }

    /**
     * Quanto manca del contributo unico (corso a quota unica o evento).
     *
     * @param  array{fee: int, summary: Summary}  $row
     */
    private static function onceLeft(array $row): int
    {
        return Pricing::remaining($row['summary']['total_due'] > 0 ? $row['summary']['total_due'] : $row['fee'], $row['summary']['total_paid']);
    }

    /** Il nome del corso se la persona non risulta più iscritta (nessuna iscrizione trovata), altrimenti null. */
    public function nameIfNotEnrolled(string $activityId, string $personId): ?string
    {
        $activity = Str::isUuid($activityId) ? Activity::query()->find($activityId) : null;
        if (! $activity instanceof Activity) {
            return null;
        }
        foreach ($this->status($activity) as $s) {
            if ($s['person_id'] === $personId && $s['active']) {
                return null;
            }
        }

        return $activity->name;
    }

    /**
     * Soldi già arrivati da chi non risulta più iscritto: si registrano comunque come entrata sul contributo del corso, con
     * la stessa voce e lo stesso IVA di un incasso normale.
     *
     * @param  list<string>  $months
     * @return string|null il numero di ricevuta
     */
    private function collectUnenrolled(Activity $activity, string $personId, string $accountId, string $date, array $months, int $cents, ?PaymentMethod $method): ?string
    {
        $fee = $this->ledger->categoryFor(CategoryKind::ActivityFee) ?? throw new ActivityError('Manca la voce «Contributo attività / corso» in prima nota.');
        ['category' => $category, 'donation' => $donation] = $this->memberFees->category($fee, $this->person($personId)['type'] ?? '');
        $vatRate = $donation ? null : $this->vat->rate($activity);
        $enrollment = Enrollment::query()->where('activity_id', $activity->id)->where('person_id', $personId)->first();
        $payer = $months === [] ? null : $enrollment?->monthPayer($months[0]);
        $for = $payer === null ? '' : ' — per '.$this->otherMemberLabel($personId);
        $year = $this->year($activity);
        $lines = [];
        foreach (array_values(array_unique($months)) as $m) {
            if (! in_array($m, $year['months'], true)) {
                throw new ActivityError('Il mese '.(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) === 1 ? self::monthLabel($m) : $m).' è fuori dall\'anno di questa attività.');
            }
            $lines[] = new IncomeLine($category, $cents, MemberFeeOption::description($donation, $activity->kind, $activity->name, self::monthLabel($m)).$for, $m, $vatRate);
        }

        return $this->ledger->recordIncome(new Income($date, $accountId, $lines, $method, $personId, true, null, $activity->id, true, $payer))['receipt'];
    }

    /** Spesa dell'attività in prima nota (categoria «Costo attività» se non indicata). */
    public function expense(string $activityId, string $accountId, string $date, int $cents, string $description, ?string $categoryId = null, ?PaymentMethod $method = null, ?string $documentRef = null): string
    {
        $activity = $this->find($activityId);
        $category = $categoryId ?? $this->ledger->categoryFor(CategoryKind::ActivityCost) ?? throw new ActivityError('Manca la voce «Costo attività» in prima nota.');

        return $this->ledger->recordExpense(new Expense($date, $accountId, $category, $cents, $method, $description !== '' ? $description : $activity->name, null, $documentRef, null, $activity->id));
    }

    /**
     * Cambio orario di un corso da un giorno in poi (piano turni, PR 3; come change_course_time del plugin 1.4.0): la fascia
     * $index si spezza, fino al giorno prima resta l'orario di prima e dal giorno scelto vale il nuovo (stesso giorno della
     * settimana, stessa fine). Dal primo giorno della fascia cambia solo l'orario. Lezioni spostate o annullate a mano restano.
     */
    public function changeCourseTime(string $id, int $index, string $from, ?string $start, ?string $end): Activity
    {
        $a = $this->find($id);
        if ($a->kind !== ActivityKind::Course) {
            throw new ActivityError('Il cambio orario delle lezioni vale per i corsi.');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || ! checkdate((int) substr($from, 5, 2), (int) substr($from, 8, 2), (int) substr($from, 0, 4))) {
            throw new ActivityError('Indica da quale giorno vale il nuovo orario.');
        }
        $year = $this->year($a);
        if ($from > $year['end']) {
            throw new ActivityError(self::beyondYear($from, $year));
        }
        $this->assertFiscalYearOpen($from);
        $rows = array_values($a->schedule);
        $r = $rows[$index] ?? null;
        if (! is_array($r)) {
            throw new ActivityError('Scegli la fascia d\'orario da cambiare.');
        }
        $until = is_string($r['until'] ?? null) ? $r['until'] : null;
        if ($until !== null && $from > $until) {
            throw new ActivityError('Quella fascia d\'orario finisce prima del giorno scelto.');
        }
        $first = is_string($r['from'] ?? null) ? $r['from'] : ($a->starts_on?->format('Y-m-d') ?? $year['start']);
        if (CourseSlotService::on($a)) {
            // Corso a turni: serve la fine, e chi ha un turno fuori dal nuovo orario blocca il cambio (come il plugin, 4/12/2026).
            if ($end === null || $start === null) {
                throw new ActivityError('Per un corso a turni indica anche l\'ora di fine del nuovo orario.');
            }
            CourseSlots::validate([['start' => $start, 'end' => $end]], $a->slot_minutes);
            $who = app(CourseSlotService::class)->outside($a, is_numeric($r['day'] ?? null) ? (int) $r['day'] : 0, max($from, $first), $start, $end);
            if ($who !== []) {
                throw new ActivityError('Questi turni sono fuori dal nuovo orario e sono assegnati: spostali in un altro turno, poi riprova. '.implode('; ', $who).'.');
            }
        }
        $out = [];
        foreach ($rows as $i => $row) {
            if ($i !== $index) {
                $out[] = $row;
            } elseif ($from <= $first) {
                $out[] = ['start' => $start, 'end' => $end] + $row; // dal primo giorno: cambia solo l'orario
            } else {
                $out[] = ['until' => date('Y-m-d', (int) strtotime($from.' -1 day'))] + $row;
                $out[] = ['day' => $row['day'] ?? null, 'start' => $start, 'end' => $end, 'from' => $from, 'until' => $until];
            }
        }
        $a->schedule = CourseSchedule::normalize($out, $a->weekdays);
        if ($a->resource_id !== null) {
            $this->assertCourseFree($a);
        }
        $a->save();

        return $a;
    }

    /** Un cambio che parte dentro un anno fiscale chiuso si rifiuta, come per le lezioni (contributi e restituzioni dipendono dal calendario). */
    public function assertFiscalYearOpen(string $date): void
    {
        $year = $this->connection()->table('app.fiscal_years')->where('status', 'closed')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->value('year');
        if (is_numeric($year)) {
            throw new ActivityError('L\'anno fiscale '.$year.' è chiuso: l\'orario di quel periodo non si cambia più. Per correggerlo riapri l\'anno dal Rendiconto.');
        }
    }

    /**
     * Il messaggio per una data oltre la fine dell'anno delle attività (come il plugin 1.4.0): quella data è dell'attività
     * dell'anno dopo, da creare con «Riproponi» se non c'è.
     *
     * @param  array{label: string, end: string}  $year
     */
    public static function beyondYear(string $date, array $year): string
    {
        return 'Il giorno '.date('d/m/Y', (int) strtotime($date)).' è fuori dall\'anno delle attività '.$year['label'].', che finisce il '
            .date('d/m/Y', (int) strtotime($year['end'])).': usa l\'attività dell\'anno dopo (se non c\'è ancora, creala con «Riproponi»).';
    }

    /** @return array{label: string, start: string, end: string, months: list<string>, next: string, previous: string} */
    public function year(Activity $activity): array
    {
        return $this->members->socialYearInfo($activity->social_year) ?? throw new ActivityError('Anno delle attività non valido.');
    }

    public static function monthLabel(string $ym): string
    {
        return self::MONTHS[(int) substr($ym, 5, 2) - 1].' '.substr($ym, 0, 4);
    }

    /**
     * @param  array<string, int>  $paid
     * @return Summary
     */
    private function summary(Activity $activity, Enrollment $e, int $fee, array $paid): array
    {
        if ($activity->kind === ActivityKind::Event || $activity->billing === Billing::Once) {
            return PaymentCalc::computeOnce($fee, $e->start_month, $e->end_month, $paid);
        }
        $end = $e->end_month;
        if ($activity->ends_on !== null) { // il corso finisce: dopo quel mese non si paga più
            $last = $activity->ends_on->format('Y-m');
            $end = $end === null ? $last : min($end, $last);
        }

        $months = $this->year($activity)['months'];
        if (CourseMonths::applies($activity)) {
            // A lezioni effettive: il dovuto di ogni mese è prezzo di una lezione × lezioni del mese, dalla prima lezione vera.
            $cm = app(CourseMonths::class);
            $today = now()->format('Y-m');
            $last = $end === null ? $today : min($end, $today);
            $dueMap = [];
            $firstLessons = [];
            foreach ($months as $m) {
                if ($m < $e->start_month || $m > $last) {
                    continue;
                }
                // Le lezioni annullate in un mese fissato escono dal dovuto (passo C5).
                $dueMap[$m] = max(0, $cm->due($activity, $e, $m, $fee)['due'] - app(LessonCreditService::class)->reduction($activity->id, $e->person_id, $m));
                $firstLessons[$m] = $cm->firstLesson($activity, $m) ?? $m.'-01';
            }

            return PaymentCalc::compute($fee, $e->start_month, $end, $today, $months, $paid, $activity->weekdays, now()->toDateString(), 1, null, $dueMap, $firstLessons);
        }

        return PaymentCalc::compute($fee, $e->start_month, $end, now()->format('Y-m'), $months, $paid, $activity->weekdays, now()->toDateString(), $activity->billing->step(), TrialService::firstMonth($activity, $e, $fee));
    }

    /** @param  list<string>  $months */
    private function defaultStart(Activity $activity, array $months): string
    {
        $candidate = max(now()->format('Y-m'), $activity->firstMonth() ?? $months[0]);

        return in_array($candidate, $months, true) ? $candidate : $months[0];
    }

    /** Il contributo di questa persona si incassa come erogazione liberale (opzione fiscale accesa e persona socia)? */
    public function paysAsDonation(string $personId): bool
    {
        return $this->memberFees->applies($this->person($personId)['type'] ?? '');
    }

    /** @return array{id: string, name: string, type: string}|null */
    private function person(string $id): ?array
    {
        return Str::isUuid($id) ? ($this->people([$id])[$id] ?? null) : null;
    }

    /**
     * Nome e tipo (in chiaro nell'anagrafica) delle persone, senza aprire i dati cifrati.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string, type: string}>
     */
    private function people(array $ids, bool $withDeleted = false): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        $query = $this->connection()->table('app.people')->whereIn('id', $ids);
        if (! $withDeleted) {
            $query->whereNull('deleted_at');
        }
        foreach ($query->get(['id', 'first_name', 'last_name', 'type']) as $p) {
            if (is_string($p->id ?? null) && is_string($p->type ?? null)) {
                $out[$p->id] = ['id' => $p->id, 'name' => trim((is_string($p->last_name ?? null) ? $p->last_name : '').' '.(is_string($p->first_name ?? null) ? $p->first_name : '')), 'type' => $p->type];
            }
        }

        return $out;
    }

    /** Ci sono prenotazioni attive su date dell'attività da oggi in poi. */
    private function bookedFromToday(string $activityId): bool
    {
        return $this->connection()->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->where('s.activity_id', $activityId)->where('b.status', 'booked')->whereNull('s.cancelled_at')
            ->where('s.session_date', '>=', now('Europe/Rome')->toDateString())->exists();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
