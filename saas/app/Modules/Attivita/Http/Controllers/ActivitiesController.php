<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Attivita\Contracts\ResourceChangeConflict;
use App\Modules\Attivita\Contracts\SportList;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Rules\CancelPolicy;
use App\Modules\Attivita\Rules\CourseSchedule;
use App\Modules\Attivita\Rules\CourseSlots;
use App\Modules\Attivita\Rules\PaymentCalc;
use App\Modules\Attivita\Rules\RedDays;
use App\Modules\Attivita\Rules\SessionRules;
use App\Modules\Attivita\Services\ActivityCopy;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CourseMonths;
use App\Modules\Attivita\Services\CourseRequestService;
use App\Modules\Attivita\Services\CourseSlotService;
use App\Modules\Attivita\Services\EventStaffService;
use App\Modules\Attivita\Services\LessonCalendar;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Attivita\Services\PublicActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Attivita\Services\TrialService;
use App\Modules\Contabilita\Contracts\Funds;
use App\Modules\Contabilita\Contracts\FundShare;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgFiscal;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CourseCoins;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Risorse\Contracts\ResourceBookings;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Attività nel gestionale: elenco con il bilancio di ciascuna, scheda con iscritti, contributi e movimenti. */
final readonly class ActivitiesController
{
    public function __construct(
        private ActivityService $activities,
        private SessionService $sessions,
        private Ledger $ledger,
        private ResourceBookings $resourceList,
        private DatabaseManager $db,
        private OrgFiscal $fiscal,
        private OrgSettings $settings,
        private TrialService $trials,
        private CourseRequestService $courseRequests,
        private LessonExceptionService $lessons,
        private Credits $credits,
        private CourseCoins $courseCoins,
        private Funds $funds,
        private Features $features,
        private ActivityCopy $copies,
        private CourseSlotService $slots,
    ) {}

    /** Richieste di iscrizione dall'area soci: la segreteria approva (una, o tutte quelle inviate insieme) o rifiuta. */
    public function approveRequest(Request $request, string $activity, string $enrollmentRequest): RedirectResponse
    {
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(fn (): RedirectResponse => back()->with('status', $this->courseRequests->approve($activity, $enrollmentRequest, is_string($user) ? $user : null)));
    }

    public function approveGroup(Request $request, string $activity, string $group): RedirectResponse
    {
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(fn (): RedirectResponse => back()->with('status', $this->courseRequests->approveGroup($activity, $group, is_string($user) ? $user : null)));
    }

    public function rejectRequest(Request $request, string $activity, string $enrollmentRequest): RedirectResponse
    {
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(fn (): RedirectResponse => back()->with('status', $this->courseRequests->reject($activity, $enrollmentRequest, is_string($user) ? $user : null)));
    }

    /** Registra un giorno di prova gratuita; per chi non è socio serve la presa visione dell'avviso sull'assicurazione. */
    public function addTrial(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate([
            'person_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'insurance_ack' => ['boolean'],
        ]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($activity, $data, $user): RedirectResponse {
            $warning = $this->trials->add($activity, Input::string($data, 'person_id'), Input::string($data, 'date'), Input::bool($data, 'insurance_ack', false), is_string($user) ? $user : null);

            return back()->with('status', $warning === '' ? 'Prova registrata.' : 'Prova registrata. '.$warning);
        });
    }

    /** «Annulla solo questa lezione» / «Annulla questa lezione e le successive». */
    public function cancelLesson(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate(['date' => ['required', 'date_format:Y-m-d'], 'following' => ['boolean'], 'note' => ['nullable', 'string', 'max:190'], 'notify' => ['boolean']]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($activity, $data, $user): RedirectResponse {
            $following = Input::bool($data, 'following', false);
            $r = $this->lessons->cancel($activity, Input::string($data, 'date'), $following, Input::optionalString($data, 'note'), Input::bool($data, 'notify', false), is_string($user) ? $user : null);
            $msg = $following
                ? $r['cancelled'].($r['cancelled'] === 1 ? ' lezione annullata' : ' lezioni annullate').' (questa e le successive; le passate restano).'
                : 'Lezione annullata.';

            return back()->with('status', $msg.self::noticeText($r['notified']));
        });
    }

    /** «Sposta a … dalle … alle …». */
    public function moveLesson(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'new_date' => ['nullable', 'string', 'max:10'], 'new_start' => ['nullable', 'string', 'max:5'],
            'new_end' => ['nullable', 'string', 'max:5'], 'note' => ['nullable', 'string', 'max:190'], 'notify' => ['boolean'],
        ]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($activity, $data, $user): RedirectResponse {
            $new = Input::optionalString($data, 'new_date') ?? '';
            $r = $this->lessons->move($activity, Input::string($data, 'date'), $new, Input::optionalString($data, 'new_start'), Input::optionalString($data, 'new_end'),
                Input::optionalString($data, 'note'), Input::bool($data, 'notify', false), is_string($user) ? $user : null);

            return back()->with('status', 'Lezione spostata al '.date('d/m/Y', (int) strtotime($new)).'.'.self::noticeText($r['notified']));
        });
    }

    public function keepLesson(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate(['date' => ['required', 'date_format:Y-m-d']]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => $this->lessons->keep($activity, Input::string($data, 'date'), is_string($user) ? $user : null),
            'Lezione del '.date('d/m/Y', (int) strtotime(Input::string($data, 'date'))).' confermata: è di nuovo in calendario.'));
    }

    /**
     * «Lezioni del mese» (corsi a lezioni): il mese in corso e il prossimo, con le lezioni fissate o previste.
     *
     * @return list<array{month: string, label: string, lessons: string, amount: string, fixed: bool, recalc: bool}>
     */
    private function monthsCard(Activity $a): array
    {
        $cm = app(CourseMonths::class);
        $out = [];
        foreach ([now('Europe/Rome')->format('Y-m'), now('Europe/Rome')->startOfMonth()->addMonth()->format('Y-m')] as $m) {
            if (! in_array($m, $this->activities->year($a)['months'], true)) {
                continue;
            }
            // Dal giorno 1 il mese in corso è fissato (regola: «le lezioni del mese si fissano al primo incasso o il giorno 1»),
            // anche se nessuno ha ancora pagato: alla prima lettura del mese si fissa.
            if ($m === now('Europe/Rome')->format('Y-m') && is_string($a->getKey())) {
                $cm->dates($a, $m);
            }
            $fixed = $cm->fixed($a, $m);
            $n = count($fixed ?? $cm->live($a, $m));
            $out[] = ['month' => $m, 'label' => ucfirst(ActivityService::monthLabel($m)), 'lessons' => $n.($n === 1 ? ' lezione' : ' lezioni'),
                'amount' => Money::format($n * $a->fee_cents).' ('.$n.' × '.Money::format($a->fee_cents).')', 'fixed' => $fixed !== null,
                'recalc' => $fixed !== null && $cm->writable($a, $m) && ! $cm->paid($a, $m)];
        }

        return $out;
    }

    /**
     * «Lezioni annullate» (corsi a lezioni): una riga per persona e lezione, con lo stato dell'importo.
     *
     * @return list<array{id: string, label: string, state: string, makeup: bool, closed: bool, refundable: int, refundable_label: string}>
     */
    private function creditsCard(Activity $a): array
    {
        $svc = app(LessonCreditService::class);
        $names = [];
        foreach ($this->activities->status($a) as $s) {
            $names[$s['person_id']] = $s['name'];
        }
        $out = [];
        foreach ($svc->credits($a->id) as $c) {
            $avail = $svc->available($a, $c);
            $state = match (true) {
                $c['status'] === 'makeup' => 'recupero il '.date('d/m/Y', (int) strtotime((string) $c['makeup_date'])),
                $c['expired_cents'] > 0 => 'chiuso: contributo per le attività dell\'associazione',
                $c['refunded_cents'] > 0 && $avail === 0 => 'restituito',
                $avail > 0 => Money::format($avail).' a favore fino al '.date('d/m/Y', (int) strtotime($c['expires_on'])),
                default => 'tolta dal dovuto',
            };
            // Fondo del referente già liquidato: la quota di questa lezione non si è potuta riprendere (E5).
            $fund = $this->db->connection($a->getConnectionName())->table('app.lesson_credits')->where('id', $c['id'])->first(['fund_base', 'fund_released', 'note']);
            $fv = $fund === null ? [] : get_object_vars($fund);
            // Riga chiusa con una nota (per esempio «restituiti 2 AssoCrediti»): la nota dice come è stata chiusa.
            if ($c['closed'] && $c['expired_cents'] === 0 && is_string($fv['note'] ?? null) && $fv['note'] !== '') {
                $state = $fv['note'];
            }
            $short = (is_numeric($fv['fund_base'] ?? null) ? (int) $fv['fund_base'] : 0) - (is_numeric($fv['fund_released'] ?? null) ? (int) $fv['fund_released'] : 0);
            if ($short > 0 && $c['status'] === 'open') {
                $state .= ' · quota istruttore già liquidata: '.Money::format($short).' non ripresi';
            }
            $out[] = ['id' => $c['id'], 'label' => date('d/m/Y', (int) strtotime($c['lesson_date'])).' · '.($names[$c['person_id']] ?? '').' · '.Money::format($c['cents']),
                'state' => $state, 'makeup' => $c['status'] === 'makeup', 'closed' => $c['closed'], 'refundable' => $avail, 'refundable_label' => Money::format($avail)];
        }

        return $out;
    }

    public function setMakeup(Request $request, string $activity, string $credit): RedirectResponse
    {
        $data = Input::of($request->validate(['date' => ['required', 'date_format:Y-m-d']]));

        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => app(LessonCreditService::class)->setMakeup($activity, $credit, Input::string($data, 'date')),
            'Recupero segnato: la lezione resta dovuta.'));
    }

    public function clearMakeup(string $activity, string $credit): RedirectResponse
    {
        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => app(LessonCreditService::class)->clearMakeup($activity, $credit), 'Recupero tolto: torna l\'importo a favore.'));
    }

    public function refundCredit(Request $request, string $activity, string $credit): RedirectResponse
    {
        $data = Input::of($request->validate(['account_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'method' => ['nullable', Rule::in(array_map(static fn (PaymentMethod $m): string => $m->value, PaymentMethod::cases()))]]));

        return $this->attempt(function () use ($activity, $credit, $data): RedirectResponse {
            $cents = app(LessonCreditService::class)->refund($activity, $credit, Input::string($data, 'account_id'), Input::string($data, 'date'), Input::optionalString($data, 'method'));

            return back()->with('status', 'Restituzione di '.Money::format($cents).' registrata in prima nota.');
        });
    }

    /** Chiude gli importi a favore scaduti: restano all'associazione. Serve la spunta di conferma. */
    public function closeExpiredCredits(Request $request): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Spunta la conferma per chiudere gli importi scaduti.']);

        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($user): RedirectResponse {
            [$n, $cents] = app(LessonCreditService::class)->closeExpired(is_string($user) ? $user : null);

            return back()->with('status', $n === 0 ? 'Nessun importo scaduto da chiudere.' : ($n === 1 ? '1 importo scaduto chiuso' : $n.' importi scaduti chiusi').' ('.Money::format($cents).'): restano all\'associazione come contributo per le attività dell\'associazione.');
        });
    }

    /** «Ricalcola <Mese Anno>»: rifà le lezioni del mese con il calendario di adesso, finché nessuno ha versato. */
    public function recalcMonth(string $activity, string $month): RedirectResponse
    {
        return $this->attempt(function () use ($activity, $month): RedirectResponse {
            $a = $this->activities->find($activity);
            $n = app(CourseMonths::class)->recalc($a, $month);

            return back()->with('status', ucfirst(ActivityService::monthLabel($month)).': '.$n.($n === 1 ? ' lezione.' : ' lezioni.'));
        });
    }

    public function restoreLesson(string $activity, string $exception): RedirectResponse
    {
        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => $this->lessons->restore($activity, $exception), 'Lezione ripristinata.'));
    }

    private static function noticeText(?int $notified): string
    {
        return $notified === null ? '' : ' Avviso inviato agli iscritti ('.$notified.').';
    }

    public function removeTrial(string $activity, string $trial): RedirectResponse
    {
        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => $this->trials->remove($trial, $activity), 'Prova tolta.'));
    }

    public function index(Request $request): Response
    {
        $years = $this->activities->years();
        $year = $request->string('anno')->toString();
        $year = in_array($year, $years, true) ? $year : $years[0];
        $rows = $this->activities->forYear($year);

        return Inertia::render('Attivita/Elenco', [
            'year' => $year,
            'years' => $years,
            'rows' => array_map(static fn (array $r): array => $r + [
                'income_label' => Money::format($r['income']),
                'expense_label' => Money::format(-$r['expense']),
                'balance_label' => Money::format($r['income'] - $r['expense']),
                'negative' => $r['income'] < $r['expense'],
            ], $rows),
            'totals' => array_map(static fn (array $b): array => [
                'label' => $b['label'],
                'income' => Money::format($b['income']),
                'expense' => Money::format(-$b['expense']),
                'balance' => Money::format($b['income'] - $b['expense']),
            ], $this->activities->totalsByFiscalYear($year, array_values(array_column($rows, 'id')))),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            // Giorni senza lezioni dell'associazione (patrono e chiusure in vigore oggi).
            'red' => $this->redSettings(),
            'canSettings' => $request->user()?->can('org.settings') ?? false,
            // Termine predefinito per annullare o cambiare data negli eventi annullabili senza un termine proprio.
            'cancelDefault' => CancelPolicy::orgDefault($this->settings->get(CancelPolicy::SETTING)),
            'cancelLabels' => CancelPolicy::labels(),
            // Importi a favore scaduti da chiudere (C6): solo con i corsi a lezioni accesi e per chi gestisce i corsi.
            'expired' => $this->features->enabled(Feature::LessonsBilling) && ($request->user()?->can('courses.manage') ?? false)
                ? array_map(static fn (array $r): string => $r['label'], app(LessonCreditService::class)->expiredOpen()) : [],
        ]);
    }

    /** @return array{patron: string, closures: string} */
    private function redSettings(): array
    {
        $history = RedDays::decodeHistory($this->settings->get(LessonCalendar::RED_HISTORY));
        $last = $history !== [] ? $history[count($history) - 1] : ['since' => '', 'patron' => '', 'closures' => ''];

        return ['patron' => RedDays::patronText($last['patron']), 'closures' => $last['closures']];
    }

    /** Patrono e chiusure: valgono da oggi, le lezioni già passate non cambiano. */
    public function saveRedDays(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['patron' => ['nullable', 'string', 'max:10'], 'closures' => ['nullable', 'string', 'max:8000']]));

        return $this->attempt(function () use ($data): RedirectResponse {
            $patron = RedDays::cleanPatron(Input::optionalString($data, 'patron') ?? '');
            $text = trim(Input::optionalString($data, 'closures') ?? '');
            RedDays::parseClosures($text);
            $history = RedDays::decodeHistory($this->settings->get(LessonCalendar::RED_HISTORY));
            $this->settings->set(LessonCalendar::RED_HISTORY, (string) json_encode(RedDays::historyAfter($history, $patron, $text, now('Europe/Rome')->toDateString()), JSON_UNESCAPED_UNICODE));

            return back()->with('status', 'Giorni senza lezioni salvati: valgono da oggi.');
        });
    }

    /** Termine predefinito degli eventi annullabili senza un termine proprio: vale da subito anche per le prenotazioni aperte. */
    public function saveCancelDefault(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['policy' => ['required', Rule::in(array_keys(CancelPolicy::labels()))]]));

        return $this->attempt(function () use ($data): RedirectResponse {
            $this->settings->set(CancelPolicy::SETTING, Input::string($data, 'policy'));

            return back()->with('status', 'Termine predefinito salvato.');
        });
    }

    public function create(Request $request): Response
    {
        return $this->form(null, $request);
    }

    public function show(Request $request, string $activity): Response
    {
        try {
            return $this->form($this->activities->find($activity), $request);
        } catch (ActivityError) {
            abort(404);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        return $this->attempt(function () use ($data): RedirectResponse {
            $a = $this->activities->save(null, $data);

            return redirect()->route('activities.show', $a->id)->with('status', 'Corso o evento creato.');
        });
    }

    public function update(Request $request, string $activity): RedirectResponse
    {
        $data = $this->validated($request);

        $move = $request->boolean('move_conflicts');

        try {
            return $this->attempt(function () use ($activity, $data, $move): RedirectResponse {
                $saved = $this->activities->save($activity, $data, $move);
                $period = $this->activities->blockPeriod($saved);

                return back()->with('status', 'Corso o evento salvato.'.($period === null ? '' : ' Risorsa tenuta occupata '.SessionRules::blockLabel($period['from'], $period['to']).'.'));
            });
        } catch (ResourceChangeConflict $e) {
            // Il modulo mostra l'elenco e propone: lasciare tutto com'è, oppure (se si può) spostare gli slot occupati sulla risorsa che si libera.
            throw ValidationException::withMessages(['resource' => $e->getMessage(), 'resource_movable' => $e->movable ? '1' : '0']);
        }
    }

    /** Cambio orario di un corso da un giorno in poi (piano turni, PR 3): la fascia si spezza al giorno scelto. */
    public function changeCourseTime(Request $request, string $activity): RedirectResponse
    {
        abort_unless($this->features->enabled(Feature::Shifts), 404);
        $data = Input::of($request->validate([
            'index' => ['required', 'integer', 'between:0,27'],
            'from' => ['required', 'date_format:Y-m-d'],
            'start' => ['required', 'string', 'max:5'],
            'end' => ['required', 'string', 'max:5'],
        ]));

        return $this->attempt(function () use ($activity, $data): RedirectResponse {
            $a = $this->activities->changeCourseTime($activity, is_numeric($data['index'] ?? null) ? (int) $data['index'] : -1, Input::string($data, 'from'),
                Input::optionalString($data, 'start'), Input::optionalString($data, 'end'));

            return back()->with('status', 'Orario cambiato dal '.date('d/m/Y', (int) strtotime(Input::string($data, 'from'))).'. Ora: '.CourseSchedule::label($a->schedule).'.');
        });
    }

    /** «Riproponi» (piano turni, PR 2): una nuova edizione con gli stessi dati, senza iscritti né prenotazioni. */
    public function repropose(Request $request, string $activity): RedirectResponse
    {
        abort_unless($this->features->enabled(Feature::Shifts), 404);
        $data = Input::of($request->validate([
            'name' => ['nullable', 'string', 'max:160'],
            'social_year' => ['nullable', 'regex:/^\d{4}(\/\d{4})?$/'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]));

        return $this->attempt(function () use ($activity, $data): RedirectResponse {
            $new = $this->copies->duplicate($activity, $data);

            return redirect()->route('activities.show', $new->id)->with('status', 'Nuova edizione creata ('.$new->social_year.'): iscrizioni e prenotazioni partono da zero.');
        });
    }

    public function archive(Request $request, string $activity): RedirectResponse
    {
        $archived = $request->boolean('archived');

        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => $this->activities->archive($activity, $archived), $archived ? 'Corso o evento archiviato.' : 'Corso o evento riattivato.'));
    }

    public function enroll(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate([
            'person_id' => ['required', 'uuid'],
            'start_month' => ['nullable', 'date_format:Y-m'],
            'slot' => ['nullable', 'string', 'max:8'],
        ]));
        $slot = $this->features->enabled(Feature::Shifts) ? Input::optionalString($data, 'slot') : null;
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($activity, $data, $slot, $user): RedirectResponse {
            $e = $slot !== null && $slot !== ''
                ? $this->activities->enrollWithSlot($activity, Input::string($data, 'person_id'), Input::optionalString($data, 'start_month'), $slot, is_string($user) ? $user : null)
                : $this->activities->enroll($activity, Input::string($data, 'person_id'), Input::optionalString($data, 'start_month'));
            $note = $this->trials->note($e->activity_id, $e->person_id);
            $share = $e->trial_from === null ? '' : ' Il primo mese si paga in proporzione: '.$e->trial_left.' su '.$e->trial_total.', dal '.date('d/m/Y', (int) strtotime($e->trial_from)).'.';

            return back()->with('status', 'Iscrizione registrata.'.($note === '' ? '' : ' '.$note).$share);
        });
    }

    /** Corsi a turno fisso (piano turni, PR 5): il turno di un iscritto dal giorno scelto in poi. */
    public function assignSlot(Request $request, string $activity, string $person): RedirectResponse
    {
        abort_unless($this->features->enabled(Feature::Shifts), 404);
        $data = Input::of($request->validate([
            'slot' => ['required', 'string', 'max:8'],
            'from' => ['required', 'date_format:Y-m-d'],
        ]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($activity, $person, $data, $user): RedirectResponse {
            $a = $this->activities->find($activity);
            $pick = CourseSlots::parse(Input::string($data, 'slot')) ?? throw new ActivityError('Scegli uno dei turni del corso.');
            if (! Enrollment::query()->where('activity_id', $a->id)->where('person_id', $person)->whereNull('end_month')->exists()) {
                throw new ActivityError('La persona non è tra gli iscritti del corso.');
            }
            $from = Input::string($data, 'from');
            $year = $this->activities->year($a);
            if ($from > $year['end']) {
                throw new ActivityError(ActivityService::beyondYear($from, $year));
            }
            $this->slots->assign($a, $person, $pick[0], $pick[1], $from, null, null, is_string($user) ? $user : null);

            return back()->with('status', 'Turno assegnato dal '.date('d/m/Y', (int) strtotime($from)).'.');
        });
    }

    /** Corsi con il turno da prenotare (piano turni, PR 6): la segreteria prenota, cambia o toglie il turno di una lezione. */
    public function bookSlot(Request $request, string $activity, string $person): RedirectResponse
    {
        abort_unless($this->features->enabled(Feature::Shifts), 404);
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['nullable', 'date_format:H:i'],
        ]));
        $user = $request->user()?->getAuthIdentifier();

        return $this->attempt(function () use ($activity, $person, $data, $user): RedirectResponse {
            $a = $this->activities->find($activity);
            $date = Input::string($data, 'date');
            $start = Input::optionalString($data, 'start');
            $day = date('d/m/Y', (int) strtotime($date));
            if ($start === null || $start === '') {
                $this->slots->unbook($a->id, $person, $date);

                return back()->with('status', 'Turno del '.$day.' tolto.');
            }
            $this->slots->book($a, $person, $date, $start, null, null, is_string($user) ? $user : null);

            return back()->with('status', 'Turno del '.$day.' prenotato alle '.$start.'.');
        });
    }

    /**
     * @return list<array{date: string, label: string, slots: list<array{start: string, end: string, left: int}>, booked: list<array{person_id: string, name: string, start: string}>}>
     */
    private function weeklyLessons(Activity $activity): array
    {
        $lessons = $this->slots->upcoming($activity, null, 8);
        $booked = $this->slots->bookings($activity->id, array_column($lessons, 'date'));

        return array_map(static fn (array $l): array => ['date' => $l['date'], 'label' => $l['label'], 'slots' => $l['slots'], 'booked' => $booked[$l['date']] ?? []], $lessons);
    }

    public function unenroll(Request $request, string $activity, string $person): RedirectResponse
    {
        $data = Input::of($request->validate(['last_month' => ['nullable', 'date_format:Y-m']]));

        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => $this->activities->unenroll($activity, $person, Input::optionalString($data, 'last_month')), 'Iscrizione chiusa.'));
    }

    // Variante del contributo e nota di un iscritto (come il plugin).
    public function enrollmentPrice(Request $request, string $activity, string $person): RedirectResponse
    {
        $data = Input::of($request->validate(['price_list' => ['nullable', 'string', 'max:40'], 'fee_note' => ['nullable', 'string', 'max:190']]));

        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => $this->activities->setEnrollmentPrice($activity, $person, Input::optionalString($data, 'price_list'), Input::optionalString($data, 'fee_note')), 'Contributo dell\'iscritto salvato.'));
    }

    public function collect(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate([
            'person_id' => ['required', 'uuid'],
            'account_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'months' => ['array', 'max:12'],
            'months.*' => ['date_format:Y-m'],
            'amount' => ['nullable', 'string', 'max:20'],
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
        ]));
        $amount = self::cents(Input::optionalString($data, 'amount'), true);
        $method = Input::optionalString($data, 'method');
        $months = array_values(array_filter(is_array($data['months'] ?? null) ? $data['months'] : [], is_string(...)));

        return $this->attempt(function () use ($activity, $data, $amount, $method, $months): RedirectResponse {
            $receipt = $this->activities->collect($activity, Input::string($data, 'person_id'), Input::string($data, 'account_id'), Input::string($data, 'date'), $months, $amount, $method === null ? null : PaymentMethod::from($method));

            return back()->with('status', $receipt === null ? 'Incasso registrato.' : "Incasso registrato: ricevuta n. {$receipt}.");
        });
    }

    public function expense(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate([
            'account_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'amount' => ['required', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:255'],
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
            'document_ref' => ['nullable', 'string', 'max:80'],
        ]));
        $amount = (int) self::cents(Input::string($data, 'amount'), false);
        $method = Input::optionalString($data, 'method');

        return $this->attempt(fn (): RedirectResponse => $this->done(fn () => $this->activities->expense(
            $activity, Input::string($data, 'account_id'), Input::string($data, 'date'), $amount, Input::optionalString($data, 'description') ?? '', null,
            $method === null ? null : PaymentMethod::from($method), Input::optionalString($data, 'document_ref'),
        ), 'Spesa registrata.'));
    }

    private function form(?Activity $activity, Request $request): Response
    {
        $year = $activity === null ? null : $this->activities->year($activity);
        $instructor = $activity?->instructor_person_id === null ? null
            : $this->db->connection($activity->getConnectionName())->table('app.people')->where('id', $activity->instructor_person_id)->first(['first_name', 'last_name']);
        $status = $activity === null ? [] : $this->activities->status($activity);
        $movements = $activity === null ? [] : $this->ledger->activityMovements($activity->id);
        $names = [];
        foreach ($status as $s) {
            $names[$s['person_id']] = $s['name'];
        }
        // Chi ha iscritto un altro socio adulto ne paga il primo mese: in segreteria si vede sempre il nome.
        $payers = [];
        $paidBy = $activity === null ? [] : Enrollment::query()->where('activity_id', $activity->id)->whereNotNull('paid_by')->get()->all();
        foreach ($paidBy as $e) {
            $p = $this->db->connection($e->getConnectionName())->table('app.people')->where('id', $e->paid_by)->first(['first_name', 'last_name']);
            $payers[$e->person_id] = trim(self::field($p, 'first_name').' '.self::field($p, 'last_name'))
                .' paga '.mb_strtolower(ActivityService::monthLabel((string) $e->paid_by_until));
        }
        // Mesi pagabili nella moneta interna (corsi con un prezzo in moneta): il pulsante della segreteria, dal saldo della persona.
        $coinMonths = [];
        if ($activity !== null && $activity->credit_price !== null && $this->credits->enabled() && ($request->user()?->can('accounting.income') ?? false)) {
            $name = $this->credits->coinName();
            foreach ($status as $s) {
                $balance = $this->credits->balance($s['person_id']);
                foreach ($this->courseCoins->payable([$s['person_id']], $s['person_id']) as $m) {
                    if ($m['activity_id'] === $activity->id) {
                        $coinMonths[$s['person_id']][] = ['month' => $m['month'], 'label' => 'Paga '.ActivityService::monthLabel($m['month']).' con '.$name->n($m['credits']).' (saldo '.$balance.')',
                            'confirm' => 'Pagare '.ActivityService::monthLabel($m['month']).' di '.$s['name'].' con '.$name->n($m['credits']).'?', 'short' => $balance < $m['credits']];
                    }
                }
            }
        }
        $totals = $activity === null ? ['income' => 0, 'expense' => 0] : ($this->ledger->activityTotals([$activity->id])[$activity->id] ?? ['income' => 0, 'expense' => 0]);

        return Inertia::render('Attivita/Scheda', [
            // Sezione «Sul sito»: solo con l'add-on Sito, a chi può modificare, per un'attività già salvata.
            'site' => $activity !== null && app(AddOns::class)->enabled(Feature::Site) && Gate::allows('people.edit')
                ? app(PublicActivityService::class)->settings($activity->id) : null,
            // «Gestori dell'evento» (staff dall'area soci): solo eventi con le date e con l'interruttore acceso.
            'eventStaff' => $activity !== null && $activity->kind->usesSessions() && $this->features->enabled(Feature::EventStaff)
                ? app(EventStaffService::class)->staff($activity->id) : null,
            'activity' => $activity === null ? null : [
                'id' => $activity->id,
                'name' => $activity->name,
                'kind' => $activity->kind->value,
                'social_year' => $activity->social_year,
                'billing' => $activity->billing->value,
                'fee' => Money::plain($activity->fee_cents),
                'guest_fee' => $activity->guest_fee_cents === null ? '' : Money::plain($activity->guest_fee_cents),
                'vat_warning' => self::vatWarning($activity->vat_rate, $this->fiscal),
                'with_vat' => $activity->vat_rate !== null,
                'vat_rate' => $activity->vat_rate ?? 0,
                'hold_hours' => $activity->hold_hours ?? '',
                'instructor_person_id' => $activity->instructor_person_id,
                'fund_mode' => $activity->fund_mode ?? '',
                'fund_value' => $activity->fund_value === null ? '' : ($activity->fund_mode === FundShare::PERCENT ? rtrim(rtrim(number_format($activity->fund_value / 100, 2, ',', ''), '0'), ',') : Money::plain($activity->fund_value)),
                'fund_label' => FundShare::label($activity->fund_mode, $activity->fund_value),
                'instructor_name' => $instructor === null ? null : trim(self::field($instructor, 'last_name').' '.self::field($instructor, 'first_name')),
                'weekdays' => $activity->weekdays,
                'schedule' => array_values($activity->schedule),
                'schedule_label' => CourseSchedule::label($activity->schedule),
                'slot_minutes' => $activity->slot_minutes,
                'slot_mode' => $activity->slot_mode ?? '',
                'slot_seats' => $activity->slot_seats,
                'slot_book' => $activity->slot_book ?? 'fixed',
                'starts_on' => $activity->starts_on?->format('Y-m-d'),
                'ends_on' => $activity->ends_on?->format('Y-m-d'),
                'location' => $activity->location,
                'notes' => $activity->notes,
                'archived' => $activity->archived_at !== null,
                'bookable' => $activity->kind->usesSessions(),
                'price_lists' => SessionRules::priceListsText($activity->price_lists),
                'variants' => $activity->kind === ActivityKind::Course ? array_map(static fn (array $l): array => ['key' => $l['key'], 'label' => $l['label'].' ('.Money::format($l['cents']).')'], $activity->price_lists) : [],
                'resource' => $activity->no_resource ? 'none' : ($activity->resource_id ?? ''),
                'occupy_on_booking' => $activity->occupy_on_booking,
                'cancellable' => $activity->cancellable,
                'ticket_qr' => $activity->ticket_qr,
                'sport' => $activity->sport ?? '',
                'discipline' => $activity->discipline ?? '',
                'cancel_policy' => $activity->cancel_policy ?? '',
                'block_on' => $activity->resource_block !== null,
                'block_with' => $activity->resource_block ?? '',
                'block_name' => $activity->resource_block_label ?? '',
                'sessions' => $activity->kind->usesSessions() ? array_map(static fn (array $x): array => $x + ['label' => SessionsController::rangeLabel($x['date'], $x['end_date'])], $this->sessions->sessions($activity)) : [],
                'packages' => $activity->kind->usesSessions() ? $this->sessions->paidPackages($activity->id) : [],
                'monthly' => $activity->kind === ActivityKind::Course && $activity->billing !== Billing::Once,
                // Prova gratuita e primo mese in proporzione (solo corsi).
                'trial_days' => $activity->trial_days,
                'credit_price' => $activity->credit_price,
                'red_days' => $activity->red_days,
                'first_month' => $activity->first_month,
                'trials' => $activity->kind === ActivityKind::Course ? array_map(static fn (array $t): array => $t + ['label' => date('d/m/Y', (int) strtotime($t['date']))], $this->trials->ofActivity($activity->id)) : [],
                'requests' => $activity->kind === ActivityKind::Course ? $this->courseRequests->waiting($activity->id) : [],
                'lessons_card' => $this->lessons->card($activity),
                'months_card' => CourseMonths::applies($activity) ? $this->monthsCard($activity) : null,
                'credits_card' => CourseMonths::applies($activity) ? $this->creditsCard($activity) : [],
                'months' => array_map(static fn (string $m): array => ['value' => $m, 'label' => ActivityService::monthLabel($m)], $year['months'] ?? []),
                'totals' => [
                    'income' => Money::format($totals['income']),
                    'expense' => Money::format(-$totals['expense']),
                    'balance' => Money::format($totals['income'] - $totals['expense']),
                    'negative' => $totals['income'] < $totals['expense'],
                ],
                'enrollments' => array_map(static fn (array $s): array => [
                    'person_id' => $s['person_id'],
                    'paid_by' => $payers[$s['person_id']] ?? null,
                    'coin_months' => $coinMonths[$s['person_id']] ?? [],
                    'name' => $s['name'],
                    'type' => $s['type'],
                    'from' => ActivityService::monthLabel($s['start_month']),
                    'to' => $s['end_month'] === null ? null : ActivityService::monthLabel($s['end_month']),
                    'active' => $s['active'],
                    'fee' => Money::plain($s['fee']),
                    'price_list' => $s['price_list'] ?? '',
                    'variant' => $s['variant'],
                    'fee_note' => $s['fee_note'] ?? '',
                    'due' => Money::format($s['summary']['total_due']),
                    'paid' => Money::format($s['summary']['total_paid']),
                    'balance' => $s['summary']['balance'],
                    'balance_label' => Money::format($s['summary']['balance']),
                    'regular' => $s['summary']['regular'],
                    'unpaid' => array_map(static fn (array $m): string => $m['month'], $s['summary']['unpaid_months']),
                    'paid_months' => array_values(array_map(static fn (array $m): string => $m['month'], array_filter($s['summary']['months'], static fn (array $m): bool => in_array($m['state'], [PaymentCalc::PAID, PaymentCalc::ADVANCE], true)))),
                ], $status),
                'movements' => array_map(static fn (array $m): array => [
                    'id' => $m['id'],
                    'date' => date('d/m/Y', (int) strtotime($m['date'])),
                    'amount' => Money::format($m['type'] === 'expense' ? -$m['cents'] : $m['cents']),
                    // Lo storno dell'entrata sta dalla parte delle entrate, col meno (come in prima nota), con «(storno)» accanto alla voce.
                    'income' => $m['type'] === 'income' || $m['reversal'],
                    'reversal' => $m['reversal'],
                    'category' => $m['category'],
                    'person' => $m['person_id'] === null ? null : ($names[$m['person_id']] ?? null),
                    'description' => $m['description'],
                    'receipt' => $m['receipt'],
                    'receipt_id' => $m['receipt_id'],
                    'voided' => $m['voided'],
                ], $movements),
            ],
            // Solo con la partita IVA: aliquote scelte in Aspetto fiscale e se i prezzi sono finali o «senza IVA».
            'fiscal' => ['hasVat' => $this->fiscal->hasVat(), 'includesVat' => $this->fiscal->includesVat(), 'rates' => $this->fiscal->rates()],
            'resources' => $this->resourceList->options(),
            'blocks' => (object) $this->activities->blocksByResource(),
            'kinds' => array_map(static fn (ActivityKind $k): array => ['value' => $k->value, 'label' => $k->label()], ActivityKind::cases()),
            // «A lezioni effettive» resta nascosto finché non è completo (importo a favore e scadenza): interruttore della piattaforma.
            'billings' => array_values(array_map(static fn (Billing $b): array => ['value' => $b->value, 'label' => $b === Billing::Lessons ? 'a lezioni effettive' : $b->label()],
                array_filter(Billing::cases(), fn (Billing $b): bool => $b !== Billing::Lessons || $this->features->enabled(Feature::LessonsBilling) || $activity?->billing === Billing::Lessons))),
            'years' => $this->activities->years(),
            'accounts' => $this->ledger->openAccounts(),
            'methods' => array_map(static fn (PaymentMethod $m): array => ['value' => $m->value, 'label' => $m->label()], PaymentMethod::cases()),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            'holds' => $this->features->enabled(Feature::BookingHolds),
            'canAccounting' => $request->user()?->can('accounting.edit') ?? false,
            // Sport tra cui scegliere (add-on Sport), o null se l'add-on non è attivo.
            'sports' => app(AddOns::class)->enabled(Feature::Sport) ? app(SportList::class)->sports() : null,
            'refunds' => $this->features->enabled(Feature::Refunds),
            // Moneta interna: il nome plurale per il campo del prezzo, o null se la funzione è spenta.
            'coins' => $this->credits->enabled() ? $this->credits->coinName()->plural : null,
            'funds' => $this->funds->enabled(),
            // Orario settimanale dei corsi (piano turni, PR 1).
            'shifts' => $this->features->enabled(Feature::Shifts),
            // Termine predefinito dell'associazione per gli eventi annullabili senza un termine proprio.
            'cancelDefaultLabel' => CancelPolicy::labels()[CancelPolicy::orgDefault($this->settings->get(CancelPolicy::SETTING))],
            // «Riproponi» (piano turni, PR 2): i valori proposti per la nuova edizione.
            'copy' => $activity !== null && $this->features->enabled(Feature::Shifts) ? $this->copies->proposal($activity) : null,
            // Corsi a turno fisso (PR 5): i turni da scegliere da oggi, con i posti liberi, e il turno di ogni iscritto.
            'slots' => $activity !== null && $this->features->enabled(Feature::Shifts) && CourseSlotService::fixed($activity) ? [
                'mode' => CourseSlots::FIXED,
                'options' => $this->slots->options($activity, now('Europe/Rome')->toDateString()),
                'people' => $this->slots->nextLabels($activity, array_values(array_map(static fn (array $s): string => $s['person_id'], array_filter($status, static fn (array $s): bool => $s['active'])))),
            ] : null,
            // Corsi con il turno da prenotare (PR 6): le prossime lezioni con i turni, i posti liberi e chi ha prenotato.
            'weekly' => $activity !== null && $this->features->enabled(Feature::Shifts) && CourseSlotService::on($activity) && CourseSlotService::mode($activity) === CourseSlots::WEEKLY
                ? $this->weeklyLessons($activity) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = Input::of($request->validate([
            'name' => ['required', 'string', 'max:160'],
            'kind' => ['required', Rule::enum(ActivityKind::class)],
            'social_year' => ['required', 'regex:/^\d{4}(\/\d{4})?$/'],
            'billing' => ['nullable', Rule::enum(Billing::class), function (string $attr, mixed $value, Closure $fail): void {
                if ($value === Billing::Lessons->value && ! $this->features->enabled(Feature::LessonsBilling)) {
                    $fail('Il pagamento a lezioni effettive non è ancora disponibile.');
                }
            }],
            'fee' => ['nullable', 'string', 'max:20'],
            'guest_fee' => ['nullable', 'string', 'max:20'],
            'instructor_person_id' => ['nullable', 'uuid'],
            'weekdays' => ['array', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'location' => ['nullable', 'string', 'max:190'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'price_lists' => ['nullable', 'string', 'max:200000'],
            'resource' => ['required', 'string', 'max:40'],
            'occupy_on_booking' => ['boolean'],
            'cancellable' => ['boolean'],
            'ticket_qr' => ['boolean'],
            'sport' => ['nullable', 'string', 'max:60'],
            'discipline' => ['nullable', 'string', 'max:120'],
            'cancel_policy' => ['nullable', Rule::in(array_keys(CancelPolicy::labels()))],
            'block_on' => ['boolean'],
            'block_with' => ['nullable', 'string', 'max:40'],
            'block_name' => ['nullable', 'string', 'max:120'],
            'with_vat' => ['boolean'],
            'vat_rate' => ['nullable', 'integer', 'min:0', 'max:30'],
            'hold_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'trial_days' => ['nullable', 'integer', 'between:0,30'],
            'credit_price' => ['nullable', 'integer', 'between:0,100000'],
            'red_days' => ['boolean'],
            'first_month' => ['nullable', Rule::in(['share', 'full'])],
            'fund_mode' => ['nullable', Rule::in(['', FundShare::FIXED, FundShare::PERCENT])],
            'fund_value' => ['nullable', 'string', 'max:20'],
            'schedule' => ['nullable', 'array', 'max:28'],
            'slot_minutes' => ['nullable', 'integer', 'between:0,720', 'not_in:1,2,3,4'],
            'slot_mode' => ['nullable', Rule::in(['single', 'seats'])],
            'slot_seats' => ['nullable', 'integer', 'between:1,500'],
            'slot_book' => ['nullable', Rule::in(['fixed', 'weekly'])],
        ]));
        $vatRate = null;
        if (Input::bool($data, 'with_vat', false)) {
            $vatRate = is_numeric($data['vat_rate'] ?? null) ? (int) $data['vat_rate'] : 0;
            if (! $this->fiscal->hasVat()) {
                throw ValidationException::withMessages(['with_vat' => 'Senza partita IVA l\'IVA non si applica.']);
            }
            if (! $this->fiscal->allows($vatRate)) {
                throw ValidationException::withMessages(['vat_rate' => 'Scegli «IVA esente» o una delle aliquote indicate in Aspetto fiscale.']);
            }
        }
        $resource = Input::string($data, 'resource');
        if ($resource !== 'none' && ! Str::isUuid($resource)) {
            throw ValidationException::withMessages(['resource' => 'Scegli dove si svolge: una risorsa, oppure «Nessuna (fuori sede)».']);
        }
        try {
            $lists = SessionRules::parsePriceLists(Input::optionalString($data, 'price_lists') ?? '');
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['price_lists' => $e->getMessage()]);
        }
        $weekdays = array_values(array_map('intval', array_filter(is_array($data['weekdays'] ?? null) ? $data['weekdays'] : [], is_numeric(...))));
        // Orario settimanale dei corsi (piano turni, PR 1): solo con l'interruttore e solo per i corsi; senza, non si tocca.
        $schedule = [];
        if ($this->features->enabled(Feature::Shifts) && Input::string($data, 'kind') === ActivityKind::Course->value && is_array($data['schedule'] ?? null)) {
            try {
                $schedule = ['schedule' => CourseSchedule::normalize($data['schedule'], $weekdays)];
            } catch (ActivityError $e) {
                throw ValidationException::withMessages(['schedule' => $e->getMessage()]);
            }
        }
        // Turni degli eventi con prenotazioni (PR 4) e dei corsi (PR 5): solo con l'interruttore; senza, non si tocca.
        if ($this->features->enabled(Feature::Shifts) && in_array(Input::string($data, 'kind'), [ActivityKind::Recurring->value, ActivityKind::Course->value], true)) {
            $schedule['slot_minutes'] = is_numeric($data['slot_minutes'] ?? null) ? (int) $data['slot_minutes'] : 0;
            $schedule['slot_mode'] = Input::optionalString($data, 'slot_mode');
            $schedule['slot_seats'] = is_numeric($data['slot_seats'] ?? null) ? (int) $data['slot_seats'] : 1;
            $schedule['slot_book'] = Input::optionalString($data, 'slot_book');
        }

        return [
            'name' => trim(Input::string($data, 'name')),
            'kind' => Input::string($data, 'kind'),
            'social_year' => Input::string($data, 'social_year'),
            'billing' => Input::optionalString($data, 'billing') ?? Billing::Monthly->value,
            'fee_cents' => self::cents(Input::optionalString($data, 'fee'), true, 'fee') ?? 0,
            'guest_fee_cents' => self::cents(Input::optionalString($data, 'guest_fee'), true, 'guest_fee'),
            'instructor_person_id' => Input::optionalString($data, 'instructor_person_id'),
            ...($this->funds->enabled() ? self::fundFields($data) : []),
            'weekdays' => $weekdays,
            ...$schedule,
            'starts_on' => Input::optionalString($data, 'starts_on'),
            'ends_on' => Input::optionalString($data, 'ends_on'),
            'location' => Input::optionalString($data, 'location'),
            'notes' => Input::optionalString($data, 'notes'),
            'price_lists' => $lists,
            'resource_id' => $resource === 'none' ? null : $resource,
            'no_resource' => $resource === 'none',
            'occupy_on_booking' => (bool) ($data['occupy_on_booking'] ?? false),
            'cancellable' => Input::bool($data, 'cancellable', false),
            'ticket_qr' => Input::bool($data, 'ticket_qr', false),
            // Sport e disciplina: si salvano solo con l'add-on Sport attivo, così spegnerlo non li cancella.
            ...(app(AddOns::class)->enabled(Feature::Sport) ? [
                'sport' => self::plain(Input::optionalString($data, 'sport')),
                'discipline' => self::plain(Input::optionalString($data, 'discipline')),
            ] : []),
            'cancel_policy' => Input::optionalString($data, 'cancel_policy'),
            'block_on' => Input::bool($data, 'block_on', false),
            'block_with' => Input::optionalString($data, 'block_with'),
            'block_name' => Input::optionalString($data, 'block_name'),
            'vat_rate' => $vatRate,
            ...($this->features->enabled(Feature::BookingHolds) && Input::string($data, 'kind') !== ActivityKind::Course->value
                ? ['hold_hours' => is_numeric($data['hold_hours'] ?? null) && (int) $data['hold_hours'] > 0 ? (int) $data['hold_hours'] : null] : []),
            // Prova gratuita e primo mese in proporzione: solo per i corsi (per gli altri restano i valori di partenza).
            'trial_days' => Input::string($data, 'kind') === ActivityKind::Course->value && is_numeric($data['trial_days'] ?? null) ? (int) $data['trial_days'] : 0,
            'red_days' => Input::bool($data, 'red_days', false),
            // Prezzo nella moneta interna: vuoto o 0 = non si paga in moneta.
            'credit_price' => is_numeric($data['credit_price'] ?? null) && (int) $data['credit_price'] > 0 ? (int) $data['credit_price'] : null,
            // Senza scelta (vecchi moduli) resta il mese intero; il modulo propone «in proporzione» per i corsi nuovi.
            'first_month' => Input::optionalString($data, 'first_month') ?? 'full',
        ];
    }

    /** Un'attività con IVA che non si può più applicare non deve incassare in silenzio senza IVA: la scheda lo dice. */
    private static function vatWarning(?int $rate, OrgFiscal $fiscal): ?string
    {
        if ($rate === null) {
            return null;
        }
        if (! $fiscal->hasVat()) {
            return 'Senza partita IVA l\'IVA non si applica: gli incassi di questa attività si registrano senza IVA.';
        }

        return $fiscal->allows($rate) ? null : 'L\'aliquota di questa attività non è più nell\'elenco di Aspetto fiscale: scegline un\'altra.';
    }

    /**
     * Parte per il rimborso (fondi, passo E2): percentuale scritta «25» o «25,5» (centesimi di punto), importo in euro.
     *
     * @param  array<mixed>  $data
     * @return array{fund_mode: string|null, fund_value: int|null}
     */
    private static function fundFields(array $data): array
    {
        $mode = Input::optionalString($data, 'fund_mode');
        $text = trim(Input::optionalString($data, 'fund_value') ?? '');
        if ($mode === null || $mode === '') {
            return ['fund_mode' => null, 'fund_value' => null];
        }
        if ($mode === FundShare::PERCENT) {
            $n = str_replace(',', '.', rtrim($text, '% '));
            $value = is_numeric($n) ? (int) round((float) $n * 100) : null;
        } else {
            $value = Money::parse($text);
        }

        return ['fund_mode' => $mode, 'fund_value' => $value];
    }

    /** Un testo corto senza tag né spazi doppi; vuoto = null. */
    private static function plain(?string $value): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $value)));

        return $value === '' ? null : $value;
    }

    private static function cents(?string $value, bool $optional, string $field = 'amount'): ?int
    {
        if ($value === null || trim($value) === '') {
            if ($optional) {
                return null;
            }
            throw ValidationException::withMessages([$field => 'Indica l\'importo.']);
        }
        $cents = Money::parse($value);
        if ($cents === null || $cents < 0 || (! $optional && $cents === 0)) {
            throw ValidationException::withMessages([$field => 'Importo non valido.']);
        }

        return $cents;
    }

    /** @param  Closure(): mixed  $action */
    private function done(Closure $action, string $message): RedirectResponse
    {
        $action();

        return back()->with('status', $message);
    }

    /** @param  Closure(): RedirectResponse  $action */
    private function attempt(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        } catch (LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
    }

    /** Un campo di testo di una riga letta dal database (vuoto se la riga o il campo mancano). */
    private static function field(?object $row, string $key): string
    {
        $v = $row === null ? null : (get_object_vars($row)[$key] ?? null);

        return is_string($v) ? $v : '';
    }
}
