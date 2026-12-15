<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Rules\CalendarView;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\ActivityVat;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\BookingTransferService;
use App\Modules\Attivita\Services\CalendarFeed;
use App\Modules\Attivita\Services\CourseSlotService;
use App\Modules\Attivita\Services\LessonCalendar;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\Input;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Date degli eventi con prenotazioni, prenotazioni, lista d'attesa, presenze e calendario delle attività. */
final readonly class SessionsController
{
    private const DAYS = ['lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'];

    public function __construct(
        private ActivityService $activities,
        private SessionService $sessions,
        private AttendanceService $attendance,
        private Ledger $ledger,
        private ActivityVat $vat,
        private Features $features,
    ) {}

    /** Cambio orario da un giorno in poi (piano turni, PR 3): le prenotazioni seguono la data, il messaggio dice chi avvisare. */
    public function changeTimes(Request $request, string $activity): RedirectResponse
    {
        abort_unless($this->features->enabled(Feature::Shifts), 404);
        $data = Input::of($request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'weekday' => ['nullable', 'integer', 'between:0,7'],
            'only_start' => ['nullable', 'string', 'max:5'],
            'start' => ['required', 'string', 'max:5'],
            'end' => ['nullable', 'string', 'max:5'],
        ]));

        return self::attempt(function () use ($activity, $data): RedirectResponse {
            $r = $this->sessions->changeTimes($activity, Input::string($data, 'from'), is_numeric($data['weekday'] ?? null) ? (int) $data['weekday'] : 0,
                Input::optionalString($data, 'only_start'), Input::optionalString($data, 'start'), Input::optionalString($data, 'end'));
            $who = array_map(static fn (array $b): string => date('d/m', (int) strtotime($b['date'])).($b['start'] === null ? '' : ' '.$b['start']).': '.implode(', ', $b['names']), $r['booked']);

            return back()->with('status', ($r['changed'] === 1 ? '1 data cambiata.' : $r['changed'].' date cambiate.')
                .($who === [] ? '' : ' Le prenotazioni restano: avvisa chi è prenotato del nuovo orario. '.implode('; ', $who).'.'));
        });
    }

    /** «Dividi in turni le date future»: le date intere future senza prenotazioni si dividono in turni; le prenotate restano. */
    public function splitIntoSlots(string $activity): RedirectResponse
    {
        abort_unless($this->features->enabled(Feature::Shifts), 404);

        return self::attempt(function () use ($activity): RedirectResponse {
            $r = $this->sessions->splitFutureIntoSlots($activity);
            $msg = $r['split'] === 0 ? 'Nessuna data da dividere.' : ($r['split'] === 1 ? '1 data divisa in turni.' : $r['split'].' date divise in turni.');

            return back()->with('status', $msg.($r['kept'] === 0 ? '' : ' '.($r['kept'] === 1 ? '1 data con prenotazioni resta intera.' : $r['kept'].' date con prenotazioni restano intere.')));
        });
    }

    public function addDates(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'weekly' => ['boolean'],
            'start' => ['nullable', 'string', 'max:5'],
            'end' => ['nullable', 'string', 'max:5'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'confirm_long' => ['boolean'],
            'location' => ['nullable', 'string', 'max:190'],
            'capacity' => ['nullable', 'integer', 'between:1,100000'],
        ]));

        return self::attempt(function () use ($activity, $data): RedirectResponse {
            $n = $this->sessions->addDates($activity, Input::string($data, 'from'), Input::optionalString($data, 'to'), Input::bool($data, 'weekly', false),
                Input::optionalString($data, 'start'), Input::optionalString($data, 'end'), Input::optionalString($data, 'location'),
                is_numeric($data['capacity'] ?? null) ? (int) $data['capacity'] : null, Input::optionalString($data, 'end_date'), Input::bool($data, 'confirm_long', false));

            return back()->with('status', $n === 0 ? 'Nessuna data nuova: c\'erano già.' : ($n === 1 ? '1 data aggiunta.' : $n.' date aggiunte.'));
        });
    }

    public function show(Request $request, string $session): Response
    {
        try {
            $s = $this->sessions->session($session);
            $a = $this->activities->find($s->activity_id);
        } catch (ActivityError) {
            abort(404);
        }
        $all = $this->sessions->sessions($a);
        $info = collect($all)->firstWhere('id', $s->id);
        // Le date su cui spostare una prenotazione (dal plugin 1.4.2): future e non annullate; il resto lo controlla lo spostamento.
        $today = now('Europe/Rome')->toDateString();
        $moveTargets = array_values(array_map(static fn (array $t): array => [
            'id' => $t['id'], 'label' => self::rangeLabel($t['date'], $t['end_date']).($t['start'] !== null && $t['start'] !== '' ? ', ore '.substr($t['start'], 0, 5) : '')
                .($t['free'] === 0 ? ' (completa)' : ($t['free'] !== null ? ' ('.$t['free'].' posti)' : '')),
        ], array_filter($all, static fn (array $t): bool => $t['id'] !== $s->id && ! $t['cancelled'] && $t['date'] >= $today)));

        return Inertia::render('Attivita/Data', [
            'activity' => ['id' => $a->id, 'name' => $a->name, 'archived' => $a->archived_at !== null],
            'session' => [
                'id' => $s->id, 'date' => $s->session_date->format('Y-m-d'), 'label' => self::rangeLabel($s->session_date->format('Y-m-d'), $s->end_date?->format('Y-m-d')),
                'end_date' => $s->end_date?->format('Y-m-d'),
                'start' => $s->start_time, 'end' => $s->end_time, 'location' => $s->location, 'capacity' => $s->capacity,
                'taken' => $info['taken'] ?? 0, 'free' => $info['free'] ?? null, 'cancelled' => $s->cancelled_at !== null,
                // Passata o in corso si decide sul giorno di fine, non su quello di inizio.
                'past' => ($s->end_date ?? $s->session_date)->format('Y-m-d') < now()->toDateString(),
                'ongoing' => $s->end_date !== null && $s->session_date->format('Y-m-d') <= now()->toDateString() && $s->end_date->format('Y-m-d') >= now()->toDateString(),
                'span_label' => $s->end_date === null ? null : self::spanLabel($s->session_date->format('Y-m-d'), $s->start_time, $s->end_date->format('Y-m-d'), $s->end_time),
            ],
            'bookings' => array_map(static fn (array $b): array => array_merge($b, [
                'fee' => Money::format($b['fee']), 'paid' => Money::format($b['paid']), 'due' => max(0, $b['fee'] - $b['paid']),
                'due_label' => Money::format(max(0, $b['fee'] - $b['paid'])),
            ]), $this->sessions->bookings($s->id)),
            'waitlist' => $this->sessions->waitlist($s->id),
            'moveTargets' => $moveTargets,
            'priceLists' => array_map(fn (array $l): array => ['key' => $l['key'], 'label' => $l['label'].' ('.Money::format($this->vat->gross($a, $l['cents'])).($l['entries'] > 1 ? ', '.$l['entries'].' ingressi' : '').')'], $a->price_lists),
            'fee' => Money::format($this->vat->gross($a, $a->fee_cents)),
            'accounts' => $this->ledger->openAccounts(),
            'methods' => array_map(static fn (PaymentMethod $m): array => ['value' => $m->value, 'label' => $m->label()], PaymentMethod::cases()),
            'today' => now()->toDateString(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            'canAccounting' => $request->user()?->can('accounting.edit') ?? false,
            'refunds' => $this->features->enabled(Feature::Refunds),
        ]);
    }

    public function update(Request $request, string $session): RedirectResponse
    {
        $data = Input::of($request->validate([
            'start' => ['nullable', 'string', 'max:5'],
            'end' => ['nullable', 'string', 'max:5'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'confirm_long' => ['boolean'],
            'location' => ['nullable', 'string', 'max:190'],
            'capacity' => ['nullable', 'integer', 'between:1,100000'],
        ]));

        return self::attempt(function () use ($session, $data): RedirectResponse {
            $in = $this->sessions->updateSession($session, Input::optionalString($data, 'start'), Input::optionalString($data, 'end'), Input::optionalString($data, 'location'),
                is_numeric($data['capacity'] ?? null) ? (int) $data['capacity'] : null, Input::optionalString($data, 'end_date'), Input::bool($data, 'confirm_long', false));

            return back()->with('status', 'Data salvata.'.self::promoted($in));
        });
    }

    public function cancel(Request $request, string $session): RedirectResponse
    {
        $future = $request->boolean('future');

        return self::attempt(function () use ($session, $future): RedirectResponse {
            $n = $this->sessions->cancelSession($session, $future);

            return back()->with('status', $n > 1 ? $n.' date annullate.' : 'Data annullata.');
        });
    }

    public function book(Request $request, string $session): RedirectResponse
    {
        $data = Input::of($request->validate([
            'person_id' => ['required', 'uuid'],
            'price_list' => ['nullable', 'string', 'max:40'],
            'use_package' => ['boolean'],
        ]));
        $user = $request->user()?->getAuthIdentifier();

        return self::attempt(function () use ($session, $data, $user): RedirectResponse {
            $this->sessions->book($session, Input::string($data, 'person_id'), Input::optionalString($data, 'price_list'), Input::bool($data, 'use_package', false), is_string($user) ? $user : null);

            return back()->with('status', 'Prenotazione registrata.');
        });
    }

    public function cancelBooking(string $booking): RedirectResponse
    {
        return self::attempt(fn (): RedirectResponse => back()->with('status', 'Prenotazione annullata.'.self::promoted($this->sessions->cancelBooking($booking))));
    }

    /** Sposta la prenotazione su un'altra data o un altro turno dello stesso evento (dal plugin 1.4.2). */
    public function moveBooking(Request $request, string $booking): RedirectResponse
    {
        $data = Input::of($request->validate(['to_session_id' => ['required', 'uuid']]));
        $user = $request->user()?->getAuthIdentifier();

        return self::attempt(fn (): RedirectResponse => back()->with('status', 'Prenotazione spostata sulla data nuova.'
            .self::promoted($this->sessions->moveBooking($booking, Input::string($data, 'to_session_id'), is_string($user) ? $user : null))));
    }

    /** «Cedi il posto» (dal plugin): senza limite di orario; se il posto lo paga un altro socio, il pagante resta lui. */
    public function transferBooking(Request $request, string $booking, BookingTransferService $transfers): RedirectResponse
    {
        $data = Input::of($request->validate(['to_person_id' => ['required', 'uuid']], [], ['to_person_id' => 'nuova persona']));
        $user = $request->user()?->getAuthIdentifier();

        return self::attempt(function () use ($transfers, $booking, $data, $user): RedirectResponse {
            $left = $transfers->remaining($transfers->byStaff($booking, Input::string($data, 'to_person_id'), is_string($user) ? $user : null));

            return back()->with('status', 'Posto ceduto: il pagamento già fatto vale per la nuova persona.'.($left > 0 ? ' Resta da pagare: '.Money::format($left).'.' : ''));
        });
    }

    public function collect(Request $request, string $booking): RedirectResponse
    {
        $data = Input::of($request->validate([
            'account_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'amount' => ['nullable', 'string', 'max:20'],
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
        ]));
        $amount = Input::optionalString($data, 'amount');
        $cents = $amount === null ? null : Money::parse($amount);
        if ($amount !== null && ($cents === null || $cents <= 0)) {
            throw ValidationException::withMessages(['amount' => 'Importo non valido.']);
        }
        $method = Input::optionalString($data, 'method');

        return self::attempt(function () use ($booking, $data, $cents, $method): RedirectResponse {
            $receipt = $this->sessions->collect($booking, Input::string($data, 'account_id'), Input::string($data, 'date'), $cents, $method === null ? null : PaymentMethod::from($method));

            return back()->with('status', $receipt === null ? 'Incasso registrato.' : "Incasso registrato: ricevuta n. {$receipt}.");
        });
    }

    public function waitlistJoin(Request $request, string $session): RedirectResponse
    {
        $data = Input::of($request->validate(['person_id' => ['required', 'uuid']]));

        return self::attempt(function () use ($session, $data): RedirectResponse {
            $this->sessions->waitlistJoin($session, Input::string($data, 'person_id'));

            return back()->with('status', 'Persona aggiunta alla lista d\'attesa.');
        });
    }

    public function waitlistLeave(string $session, string $person): RedirectResponse
    {
        return self::attempt(function () use ($session, $person): RedirectResponse {
            $this->sessions->waitlistLeave($session, $person);

            return back()->with('status', 'Persona tolta dalla lista d\'attesa.');
        });
    }

    /** Il registro di un giorno con il riepilogo del mese. */
    public function attendance(Request $request, string $activity): Response
    {
        try {
            $a = $this->activities->find($activity);
        } catch (ActivityError) {
            abort(404);
        }
        $today = now('Europe/Rome')->toDateString();
        $month = $request->string('mese')->toString();
        $asked = $request->string('giorno')->toString();
        // Senza mese vale quello del giorno chiesto (un link a un giorno del mese dopo apre quel mese), altrimenti quello in corso.
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? $month
            : (preg_match('/^\d{4}-(0[1-9]|1[0-2])-\d{2}$/', $asked) === 1 ? substr($asked, 0, 7) : substr($today, 0, 7));
        $first = $month.'-01';
        $last = date('Y-m-t', (int) strtotime($first));
        $dates = $this->attendance->lessonDates($a, $first, $last);
        $day = $request->string('giorno')->toString();
        if (! in_array($day, $dates, true)) {
            $past = array_values(array_filter($dates, static fn (string $d): bool => $d <= $today));
            $day = $past !== [] ? $past[count($past) - 1] : ($dates[0] ?? null);
        }
        $marks = $day === null ? [] : $this->attendance->marks($a->id, $day);
        $summary = $this->attendance->summary($a->id, $first, $last);
        // Orario della lezione accanto al giorno (piano turni, PR 1b): solo i corsi con l'orario settimanale.
        $times = $a->kind === ActivityKind::Course ? LessonCalendar::times($a, $dates) : [];
        $withTime = static fn (string $d): string => self::dayLabel($d).(($times[$d] ?? []) === [] ? '' : ', '.implode(' e ', array_map(static fn (array $t): string => $t['start'].($t['end'] === null ? '' : '–'.$t['end']), $times[$d])));

        return Inertia::render('Attivita/Presenze', [
            'activity' => ['id' => $a->id, 'name' => $a->name, 'slot_course' => CourseSlotService::on($a)],
            'month' => $month,
            'monthLabel' => ActivityService::monthLabel($month),
            'previous' => date('Y-m', (int) strtotime($first.' -1 month')),
            'next' => date('Y-m', (int) strtotime($first.' +1 month')),
            'dates' => array_map(static fn (string $d): array => ['value' => $d, 'label' => self::dayLabel($d), 'done' => in_array($d, $summary['dates'], true)], $dates),
            'day' => $day,
            'dayLabel' => $day === null ? null : $withTime($day),
            'span' => $day === null ? null : $this->attendance->span($a, $day),
            'future' => $day !== null && $day > $today,
            'saved' => $marks !== [],
            'roster' => $day === null ? [] : array_map(static fn (array $p): array => $p + ['present' => $marks[$p['id']] ?? true], $this->attendance->roster($a, $day)),
            'summary' => [
                'dates' => array_map(static fn (string $d): array => ['value' => $d, 'label' => date('j', (int) strtotime($d))], $summary['dates']),
                'people' => $summary['people'],
            ],
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function saveAttendance(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now()->addYears(10)->toDateString()],
            'present' => ['array', 'max:1000'],
            'present.*' => ['uuid'],
        ]));
        $user = $request->user()?->getAuthIdentifier();
        $present = array_values(array_filter(is_array($data['present'] ?? null) ? $data['present'] : [], is_string(...)));

        return self::attempt(function () use ($activity, $data, $present, $user): RedirectResponse {
            $n = $this->attendance->save($activity, Input::string($data, 'date'), $present, is_string($user) ? $user : null);

            return back()->with('status', 'Presenze registrate: '.count($present).' su '.$n.'.');
        });
    }

    /** Lezioni e date in vista giorno, settimana (da $dal) o mese. */
    public function calendar(Request $request): Response
    {
        $from = $request->string('dal')->toString();
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1 && strtotime($from) !== false ? $from : now('Europe/Rome')->toDateString();
        $view = CalendarView::normalize($request->string('vista')->toString());
        $range = CalendarView::range($view, $from);
        $items = $this->attendance->calendar($range['from'], $range['to']);
        $days = [];
        for ($d = $range['from']; $d <= $range['to']; $d = date('Y-m-d', (int) strtotime($d.' +1 day'))) {
            $days[] = ['date' => $d, 'label' => self::dayLabel($d), 'items' => array_values(array_filter($items, static fn (array $x): bool => $x['date'] === $d))];
        }

        return Inertia::render('Attivita/Calendario', [
            'view' => $view,
            'from' => $range['from'],
            'previous' => $range['previous'],
            'next' => $range['next'],
            'days' => $days,
            // Collegamento al calendario (Google, Apple, Outlook): lo vede e lo gestisce chi cura le impostazioni.
            'feed' => ($request->user()?->can('org.settings') ?? false) ? self::feed(app(CalendarFeed::class)) : null,
        ]);
    }

    /** @return array{enabled: bool, url: string|null, webcal: string|null, google: string|null} */
    private static function feed(CalendarFeed $feed): array
    {
        $url = $feed->enabled() ? $feed->url() : null;
        $webcal = $url === null ? null : (string) preg_replace('#^https?://#i', 'webcal://', $url);

        return ['enabled' => $feed->enabled(), 'url' => $url, 'webcal' => $webcal, 'google' => $webcal === null ? null : 'https://calendar.google.com/calendar/r?cid='.rawurlencode($webcal)];
    }

    public static function dayLabel(string $date): string
    {
        $t = (int) strtotime($date);

        return self::DAYS[(int) date('N', $t) - 1].' '.date('j', $t).' '.explode(' ', ActivityService::monthLabel(date('Y-m', $t)))[0];
    }

    /** «Da sabato 12 giugno 2026, ore 21:30, a domenica 13 giugno 2026, ore 01:00» (come nel plugin). */
    public static function spanLabel(string $from, ?string $start, string $to, ?string $end): string
    {
        $full = static function (string $d, ?string $time): string {
            $t = (int) strtotime($d);

            return self::DAYS[(int) date('N', $t) - 1].' '.date('j', $t).' '.ActivityService::monthLabel(date('Y-m', $t)).($time !== null ? ', ore '.$time : '');
        };

        return 'Da '.$full($from, $start).', a '.$full($to, $end);
    }

    /** «dal 12 al 14 giugno», «dal 30 maggio al 2 giugno»; una data di un giorno è «sabato 13 giugno». */
    public static function rangeLabel(string $date, ?string $endDate): string
    {
        if ($endDate === null) {
            return self::dayLabel($date);
        }
        $a = (int) strtotime($date);
        $b = (int) strtotime($endDate);
        $month = static fn (int $t): string => explode(' ', ActivityService::monthLabel(date('Y-m', $t)))[0];

        return 'dal '.date('j', $a).($month($a) === $month($b) ? '' : ' '.$month($a)).' al '.date('j', $b).' '.$month($b);
    }

    /** @param  list<string>  $names */
    private static function promoted(array $names): string
    {
        return $names === [] ? '' : ' Dalla lista d\'attesa: '.implode(', ', $names).'.';
    }

    /** @param  Closure(): RedirectResponse  $action */
    private static function attempt(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (ActivityError|LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
    }
}
