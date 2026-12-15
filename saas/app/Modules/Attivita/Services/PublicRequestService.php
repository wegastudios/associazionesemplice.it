<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\ActivityKind;
use App\Modules\Attivita\Contracts\Billing;
use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Attivita\Mail\PublicRequestMail;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\PublicRequest;
use App\Modules\Attivita\Rules\CourseSlots;
use App\Modules\Attivita\Rules\SessionRules;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\BankTransfer;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\MailText;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Contracts\SiteGuests;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Richieste dal sito per chi non è socio (dal plugin, EventRequests): un posto a una data di un evento, anche per più persone
 * insieme, o l'iscrizione a un corso. Il Sito mostra il modulo e manda il collegamento di conferma; qui si registra la richiesta,
 * la si conferma, la si prenota da sola o la si mette nella coda della segreteria (i corsi sempre), e il lavoro orario libera i
 * posti e le iscrizioni non pagati e cancella le richieste vecchie.
 *
 * Come il plugin: chi scrive non scopre mai se un codice fiscale è di un socio (stesso esito di una richiesta da esaminare);
 * una scheda di ospite con lo stesso codice fiscale ma altri dati non si riusa senza la segreteria; un ospite che ha raggiunto il
 * limite di partecipazioni va invitato ad associarsi, salvo che il contributo degli ospiti sia più alto di quello dei soci; per più
 * persone tutti o nessuno, e paga chi ha scritto. Nel registro solo id e conteggi, mai dati personali.
 *
 * @phpstan-import-type Opening from PublicRequests
 * @phpstan-import-type OpenDate from PublicRequests
 * @phpstan-import-type SiteApplicant from SiteGuests
 * @phpstan-import-type KnownPerson from SiteGuests
 *
 * @phpstan-type Outcome array{ok: bool, message: string, status: string}
 * @phpstan-type QueueRow array{id: string, activity_id: string, activity: string, course: bool, date: string, name: string, others: list<string>, seats: int, slot: string|null, email: string, phone: string, since: string, member: string|null, differs: string|null, join: string|null}
 */
final readonly class PublicRequestService implements PublicRequests
{
    /** Impostazione dell'ente: richieste al massimo in coda (da approvare e da confermare nelle ultime 24 ore). */
    public const MAX = 'attivita.public_requests_max';

    /** Come il plugin (event_requests_max). */
    public const MAX_DEFAULT = 100;

    /** Ore per aprire il collegamento dell'email. */
    public const CONFIRM_HOURS = 24;

    /** Giorni dopo cui si cancellano le richieste non approvate e quelle chiuse (contengono dati personali). */
    public const KEEP_DAYS = 30;

    /** Posti chiesti al massimo da una stessa email nelle ultime 24 ore (come il plugin, event_seats_per_email). */
    public const SEATS_PER_EMAIL = 20;

    /** Posti chiesti al massimo da una stessa connessione nelle ultime 24 ore (come il plugin, event_seats_per_ip). */
    public const SEATS_PER_IP = 40;

    /** Ore per pagare quando l'attività non ha le sue (activities.hold_hours). */
    public const PAY_HOURS = 24;

    /** Il collegamento arriva dall'indirizzo: solo questi caratteri, prima di calcolarne l'impronta. */
    private const TOKEN_FORMAT = '/^[A-Za-z0-9_-]{16,200}$/';

    private const FIELDS = ['tax_code', 'birth_date'];

    /** Dati del modulo che, prenotata la richiesta, stanno nelle schede: dalla richiesta si tolgono. */
    private const CARD_DATA = ['companions' => true, 'birth_place' => true, 'address' => true, 'zip' => true, 'city' => true, 'province' => true];

    /** Per quanto si contano le richieste scartate (come il plugin: «negli ultimi giorni»). */
    private const DROPPED_SECONDS = 7 * 86400;

    /** Scartate perché la coda era al tetto, o perché la stessa email o connessione aveva già chiesto molti posti. */
    private const DROPPED_QUEUE = 'queue';

    private const DROPPED_SEATS = 'seats';

    private const CLOSED = 'Per questa attività non si può chiedere un posto dal sito.';

    private const COURSE_CLOSED = 'In questo momento non si può chiedere l\'iscrizione a questo corso dal sito: rivolgiti alla segreteria.';

    private const NO_DATES = 'In questo momento non ci sono date con posti liberi.';

    private const GONE = 'Ci dispiace, la data che hai chiesto non è più disponibile. Guarda il calendario degli eventi sul sito.';

    private const COURSE_GONE = 'Ci dispiace, il corso che hai chiesto non è più disponibile. Guarda i corsi sul sito o scrivi alla segreteria.';

    private const FULL = 'Ci dispiace, i posti per questa data sono esauriti. Puoi scegliere un\'altra data o scrivere alla segreteria.';

    private const FULL_GROUP = 'Ci dispiace, i posti per questa data sono esauriti o non bastano per tutte le persone indicate. Puoi scegliere un\'altra data o scrivere alla segreteria.';

    private const REVIEW = 'Email confermata. La segreteria esamina la richiesta e ti scrive appena è approvata.';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Features $features,
        private SessionService $sessions,
        private ActivityService $activities,
        private CourseSlotService $slots,
        private RegistrationCancellation $cancellation,
        private GuestInvites $invites,
        private SiteGuests $guests,
        private OrgContacts $contacts,
        private BankTransfer $bank,
        private OrgSettings $settings,
        private RateLimiter $limiter,
        private AuditLog $audit,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::PublicRequests);
    }

    public function open(string $activityId): array
    {
        $closed = static fn (string $reason, string $kind = '', string $name = ''): array => [
            'open' => false, 'reason' => $reason, 'kind' => $kind, 'name' => $name, 'dates' => [], 'fee_cents' => 0, 'prepay' => false, 'approval' => false, 'fields' => self::FIELDS,
        ];
        if (! $this->enabled()) {
            return $closed(self::CLOSED); // interruttore spento: nessuna query
        }
        $a = Str::isUuid($activityId) ? Activity::query()->find($activityId) : null;
        if ($a === null || $a->archived_at !== null || $a->getAttribute('on_site') !== true) {
            return $closed(self::CLOSED);
        }
        if ($a->getAttribute('site_requests') !== true) {
            return $closed(self::CLOSED, $a->kind->value, $a->name);
        }
        if ($a->kind === ActivityKind::Course) {
            $month = $this->courseMonth($a);
            if ($month === null) {
                return $closed(self::COURSE_CLOSED, $a->kind->value, $a->name);
            }
            $fee = $this->sessions->previewFee($a, true);

            return [
                'open' => true,
                'reason' => null,
                'kind' => $a->kind->value,
                'name' => $a->name,
                'dates' => [],
                'fee_cents' => $fee,
                'prepay' => $fee > 0,
                'approval' => true, // l'iscrizione a un corso la approva sempre la segreteria
                'fields' => self::FIELDS,
                'max_seats' => 1,
                'fee_unit' => $fee > 0 ? $a->billing->label() : '',
                'slots' => $this->slotsOpen($a) ? $this->slots->options($a, CourseSlots::enrollFrom($month, self::today())) : [],
            ];
        }
        if (! $a->kind->usesSessions()) {
            return $closed('Dal sito si può chiedere un posto solo per gli eventi con date: per questa attività rivolgiti alla segreteria.', $a->kind->value, $a->name);
        }
        $fee = $this->sessions->previewFee($a, true);
        $dates = $this->openDates($a);

        return [
            'open' => $dates !== [],
            'reason' => $dates === [] ? self::NO_DATES : null,
            'kind' => $a->kind->value,
            'name' => $a->name,
            'dates' => $dates,
            'fee_cents' => $fee,
            'prepay' => $fee > 0,
            'approval' => $a->getAttribute('site_approval') === true,
            'fields' => self::FIELDS,
            'max_seats' => self::maxSeats($a),
            'fee_unit' => '',
            'slots' => [],
        ];
    }

    public function request(string $activityId, ?string $sessionId, array $person): string
    {
        if (! $this->enabled()) {
            throw new ActivityError(self::CLOSED);
        }
        $open = $this->open($activityId);
        if (! $open['open'] && $open['reason'] !== self::NO_DATES) {
            throw new ActivityError($open['reason'] ?? self::CLOSED);
        }
        $course = $open['kind'] === ActivityKind::Course->value;
        $chosen = null;
        foreach ($open['dates'] as $d) {
            if ($d['session_id'] === $sessionId) {
                $chosen = $d;
            }
        }
        if (! $course && ($chosen === null || $sessionId === null)) {
            throw new ActivityError('Scegli una delle date indicate.');
        }
        ['errors' => $errors, 'applicant' => $applicant] = $this->guests->check($person);
        ['errors' => $more, 'people' => $companions, 'minor' => $minor, 'adults' => $adults] = $this->companions($person, $applicant['tax_code'], $open['max_seats'] ?? 1, $course);
        $errors = array_values(array_unique([...$errors, ...$more]));
        if ($errors !== []) {
            throw new ActivityError(implode(' ', $errors));
        }
        $seats = 1 + count($companions);
        $free = $chosen['free'] ?? null;
        if ($free !== null && $free < $seats) {
            throw new ActivityError('Non ci sono posti per tutti: ne '.($free === 1 ? 'resta 1.' : 'restano '.$free.'.'));
        }
        $slot = $course ? $this->chosenSlot($open['slots'] ?? [], $person['slot'] ?? null) : null;
        $note = is_string($person['note'] ?? null) ? mb_substr(trim($person['note']), 0, 500) : '';
        $where = $this->officeSuffix();
        // Coda al tetto: la richiesta non si registra e chi scrive lo legge subito (come queue_refusal del plugin).
        if ($this->queueFull()) {
            $this->countDropped(self::DROPPED_QUEUE);
            throw new ActivityError('In questo momento non possiamo ricevere altre richieste per questa attività: riprova più tardi o scrivi alla segreteria'.$where.'.');
        }
        // Troppi posti dalla stessa email o connessione nelle ultime 24 ore (come admit del plugin): si dice apertamente, nessuna richiesta.
        $emailHash = hash('sha256', Str::lower($applicant['email']));
        $asked = PublicRequest::query()->where('email_hash', $emailHash)->where('created_at', '>', now()->subHours(24))->sum('seats');
        if ((is_numeric($asked) ? (int) $asked : 0) + $seats > self::SEATS_PER_EMAIL) {
            $this->countDropped(self::DROPPED_SEATS);
            throw new ActivityError('Con questo indirizzo email sono già stati chiesti molti posti nelle ultime 24 ore: per altri posti scrivi alla segreteria'.$where.'.');
        }
        $ip = is_string($person['ip'] ?? null) ? trim($person['ip']) : '';
        $ipKey = $ip === '' ? null : 'public-request-seats:'.$this->context->require()->id.':'.hash('sha256', $ip);
        if ($ipKey !== null) {
            if ($this->attempts($ipKey) + $seats > self::SEATS_PER_IP) {
                $this->countDropped(self::DROPPED_SEATS);
                throw new ActivityError('Da questa connessione sono già stati chiesti molti posti nelle ultime 24 ore: riprova più tardi o scrivi alla segreteria'.$where.'.');
            }
        }
        $token = bin2hex(random_bytes(32));
        $row = PublicRequest::query()->create([
            'activity_id' => $activityId,
            'session_id' => $course ? null : $sessionId,
            'seats' => $seats,
            // I dati facoltativi lasciati vuoti non si conservano.
            'applicant' => array_filter($applicant, static fn (string $v): bool => $v !== '') + ($note !== '' ? ['note' => $note] : []) + ($companions !== [] ? ['companions' => $companions] : [])
                + ($minor ? ['guardian_ok' => true] : []) + ($adults > 0 ? ['adults_ok' => true] : []) + ($slot !== null ? ['slot' => $slot] : []),
            'email_hash' => $emailHash,
            'token_hash' => hash('sha256', $token),
            'status' => 'new',
        ]);
        if ($ipKey !== null) {
            $this->limiter->increment($ipKey, 86400, $seats);
        }
        // Niente dati personali nel registro; «guardian» = chi scrive ha dichiarato di rispondere dei minorenni indicati,
        // «adults_notice» = quanti altri adulti, per i quali ha dichiarato che hanno letto l'informativa.
        $this->audit->record('public_request.created', 'app.public_requests', $row->id, ['activity' => $activityId, 'session' => $course ? null : $sessionId, 'seats' => $seats] + ($minor ? ['guardian' => true] : []) + ($adults > 0 ? ['adults_notice' => $adults] : []));

        return $token;
    }

    public function confirm(string $token): string
    {
        if (preg_match(self::TOKEN_FORMAT, $token) !== 1 || ! $this->enabled()) {
            return self::INVALID;
        }
        $row = PublicRequest::query()->where('token_hash', hash('sha256', $token))->first();
        if ($row === null) {
            return self::INVALID;
        }
        if ($row->status !== 'new') {
            return self::result($row->status); // già confermata (come ALREADY del plugin)
        }
        if ($row->created_at->lt(now()->subHours(self::CONFIRM_HOURS))) {
            return self::INVALID;
        }
        // Presa atomica: con due conferme insieme (doppio clic, più schede) una sola va avanti, l'altra legge lo stato.
        $taken = $this->connection()->table('app.public_requests')->where('id', $row->id)->where('status', 'new')
            ->update(['status' => 'approval', 'confirmed_at' => now()]);
        if ($taken !== 1) {
            $now = PublicRequest::query()->whereKey($row->id)->value('status');

            return self::result(is_string($now) ? $now : '');
        }
        $this->audit->record('public_request.confirmed', 'app.public_requests', $row->id, ['activity' => $row->activity_id]);
        $activity = Activity::query()->find($row->activity_id);
        $course = $activity !== null && $activity->kind === ActivityKind::Course; // l'iscrizione a un corso la approva sempre la segreteria
        if ($activity !== null && ($course || $activity->getAttribute('site_approval') === true)) {
            $name = MailText::plain($activity->name);
            $this->staffMail($activity, 'Richiesta di '.($course ? 'iscrizione' : 'partecipazione').' da approvare: '.$activity->name, [
                $course ? 'è arrivata una richiesta di iscrizione al corso «'.$name.'».' : 'è arrivata una richiesta di partecipazione a «'.$name.'» ('.self::seatsText($row->seats).').',
                'Approvala o rifiutala dalle richieste dal sito.',
            ]);
            $this->reviewNotice($row, $activity->name);

            return self::PENDING;
        }

        return self::result($this->process($row->id, false, null)['status']);
    }

    /**
     * Richieste confermate in attesa della segreteria, dalla più vecchia; con l'avviso se il codice fiscale è di un socio o di
     * una scheda con altri dati, o se un ospite ha raggiunto il limite di partecipazioni ed è da invitare ad associarsi.
     *
     * @return list<QueueRow>
     */
    public function pending(): array
    {
        $rows = PublicRequest::query()->where('status', 'approval')->orderBy('created_at')->limit(200)->get();
        $activities = Activity::query()->whereIn('id', $rows->pluck('activity_id')->all())->get()->keyBy('id');
        $dates = $this->connection()->table('app.activity_sessions')->whereIn('id', array_values(array_filter($rows->pluck('session_id')->all(), is_string(...))))
            ->selectRaw('id, session_date::text AS day, start_time')->get()->keyBy('id');
        $out = [];
        foreach ($rows as $r) {
            $a = $activities->get($r->activity_id);
            $s = $r->session_id === null ? null : $dates->get($r->session_id);
            $day = is_object($s) && is_string($s->day ?? null) ? date('d/m/Y', (int) strtotime($s->day)) : '';
            $time = is_object($s) && is_string($s->start_time ?? null) ? ' alle '.substr($s->start_time, 0, 5) : '';
            $members = [];
            $differs = [];
            $guests = [];
            foreach ($this->people($r) as $p) {
                $known = $this->guests->byTaxCode($p['tax_code']);
                if ($known === null) {
                    continue;
                }
                $name = trim($known['first_name'].' '.$known['last_name']);
                if ($known['type'] !== MemberType::Guest->value) {
                    $members[] = $name;

                    continue;
                }
                $guests[$known['id']] = $name;
                if (! self::samePerson($known, $p)) {
                    $differs[] = $name;
                }
            }
            $join = $a !== null && $r->session_id !== null ? self::overText($this->overLimit($a, array_keys($guests)), $guests) : '';
            $out[] = [
                'id' => $r->id,
                'activity_id' => $r->activity_id,
                'activity' => $a === null ? '' : $a->name,
                'course' => $r->session_id === null,
                'date' => $day.$time,
                'name' => trim($r->field('first_name').' '.$r->field('last_name')),
                'others' => array_map(static fn (array $p): string => trim($p['first_name'].' '.$p['last_name']).($p['minor'] ? ' (minorenne)' : ''), $r->companions()),
                'seats' => $r->seats,
                'slot' => $a === null ? null : $this->slotLabel($a, $r->field('slot')),
                'email' => $r->field('email'),
                'phone' => $r->field('phone'),
                'since' => ($r->confirmed_at ?? $r->created_at)->setTimezone('Europe/Rome')->format('d/m/Y H:i'),
                'member' => $members === [] ? null : implode(', ', $members),
                'differs' => $differs === [] ? null : implode(', ', $differs),
                'join' => $join === '' ? null : $join,
            ];
        }

        return $out;
    }

    /** Quante richieste aspettano la segreteria. */
    public function pendingCount(): int
    {
        return PublicRequest::query()->where('status', 'approval')->count();
    }

    /** La coda ha raggiunto il tetto: le richieste nuove non entrano. */
    public function queueFull(): bool
    {
        return $this->openCount() >= $this->max();
    }

    /**
     * Gli avvisi sulla coda per la segreteria (queue_alert del plugin): `full` quando è al tetto, con quante richieste nuove sono
     * state scartate negli ultimi giorni; `seats` se ne sono state respinte perché una email o una connessione aveva già chiesto
     * molti posti. Sono solo conteggi, senza dati di chi scriveva.
     *
     * @return array{full: string|null, seats: string|null}
     */
    public function queueAlert(): array
    {
        $open = $this->openCount();
        $max = $this->max();
        $dropped = $this->attempts($this->droppedKey(self::DROPPED_QUEUE));
        $seats = $this->attempts($this->droppedKey(self::DROPPED_SEATS));

        return [
            'full' => $open < $max ? null : 'Ce ne sono '.$open.' in attesa (il limite è '.$max.')'
                .($dropped > 0 ? ' e '.$dropped.($dropped === 1 ? ' nuova richiesta è stata scartata' : ' nuove richieste sono state scartate').' negli ultimi giorni' : '')
                .': chi scrive adesso legge di riprovare più tardi o di scrivere alla segreteria. Approva o rifiuta quelle in attesa.',
            'seats' => $seats === 0 ? null : ($seats === 1 ? '1 richiesta è stata respinta' : $seats.' richieste sono state respinte')
                .' negli ultimi giorni perché una email o una connessione aveva già chiesto molti posti.',
        ];
    }

    /** La segreteria approva: si prenota (o si iscrive) anche con dati diversi da una scheda esistente (si usa quella). */
    public function approve(string $id, ?string $userId = null): string
    {
        $r = $this->process($id, true, $userId);
        if (! $r['ok'] && $r['status'] === 'approval') {
            throw new ActivityError($r['message']);
        }

        return $r['message'];
    }

    public function reject(string $id, ?string $userId = null): string
    {
        $row = $this->connection()->transaction(function () use ($id, $userId): PublicRequest {
            $row = Str::isUuid($id) ? PublicRequest::query()->whereKey($id)->lockForUpdate()->first() : null;
            if ($row === null || $row->status !== 'approval') {
                throw new ActivityError('Richiesta non trovata o già gestita.');
            }
            $email = $row->field('email');
            $row->fill(['status' => 'rejected', 'decided_at' => now(), 'decided_by' => $userId, 'applicant' => ['email' => $email]])->save();

            return $row;
        });
        $this->audit->record('public_request.rejected', 'app.public_requests', $row->id, ['activity' => $row->activity_id]);
        $this->mail($row->field('email'), 'Richiesta non accolta', 'Ciao,', [
            'purtroppo la tua richiesta di '.($row->session_id === null ? 'iscrizione' : 'partecipazione').' non è stata accolta. Per informazioni scrivi alla segreteria'.$this->officeSuffix().'.',
        ]);

        return 'Richiesta rifiutata: chi l\'ha fatta è stato avvisato.';
    }

    /**
     * Lavoro orario: cancella le richieste mai confermate (24 ore) e quelle non approvate dopo 30 giorni, libera i posti e le
     * iscrizioni non pagati entro il termine e cancella dopo 30 giorni le richieste chiuse (contengono dati personali). Con $dry
     * conta soltanto.
     *
     * @return array{unconfirmed: int, unapproved: int, released: int, purged: int}
     */
    public function run(bool $dry = false): array
    {
        if (! $this->enabled()) {
            return ['unconfirmed' => 0, 'unapproved' => 0, 'released' => 0, 'purged' => 0];
        }
        $unconfirmed = PublicRequest::query()->where('status', 'new')->where('created_at', '<', now()->subHours(self::CONFIRM_HOURS));
        $unapproved = PublicRequest::query()->where('status', 'approval')->where('created_at', '<', now()->subDays(self::KEEP_DAYS));
        $closed = PublicRequest::query()->whereIn('status', ['booked', 'rejected', 'expired'])->whereNull('deadline')
            ->whereRaw('coalesce(decided_at, confirmed_at, created_at) < ?', [now()->subDays(self::KEEP_DAYS)->toIso8601String()]);
        $out = ['unconfirmed' => $unconfirmed->count(), 'unapproved' => $unapproved->count(), 'released' => 0, 'purged' => $closed->count()];
        $out['released'] = $this->release($dry);
        if ($dry) {
            return $out;
        }
        $unconfirmed->delete();
        $unapproved->delete();
        $closed->delete();
        if ($out['unconfirmed'] + $out['unapproved'] + $out['purged'] > 0) {
            $this->audit->record('public_request.pruned', 'app.public_requests', null, ['unconfirmed' => $out['unconfirmed'], 'unapproved' => $out['unapproved'], 'closed' => $out['purged']]);
        }

        return $out;
    }

    /**
     * Termine di pagamento passato senza nulla incassato: i posti della richiesta (tutti insieme) o l'iscrizione al corso
     * tornano liberi e chi ha scritto lo legge per email.
     */
    private function release(bool $dry): int
    {
        $due = PublicRequest::query()->where('status', 'booked')->whereNotNull('deadline')->where('deadline', '<=', now())->orderBy('deadline')->get();
        $bookings = [];
        foreach ($due as $r) {
            if ($r->booking_id !== null) {
                $bookings[$r->id][] = $r->booking_id;
            }
        }
        foreach ($this->connection()->table('app.public_request_people')->whereIn('request_id', array_keys($bookings))->orderBy('seat')->get(['request_id', 'booking_id']) as $p) {
            if (is_string($p->request_id ?? null) && is_string($p->booking_id ?? null)) {
                $bookings[$p->request_id][] = $p->booking_id;
            }
        }
        $all = array_merge(...array_values($bookings));
        // Un posto pagato e poi ceduto: l'incasso segue il posto, ma la richiesta resta pagata.
        $moved = [];
        foreach ($this->connection()->table('app.booking_payments as p')->join('app.booking_payment_moves as m', 'm.transaction_id', '=', 'p.transaction_id')
            ->whereIn('p.booking_id', $all)->distinct()->get(['p.booking_id as from_id', 'm.booking_id as to_id']) as $m) {
            if (is_string($m->from_id ?? null) && is_string($m->to_id ?? null)) {
                $moved[$m->from_id][] = $m->to_id;
            }
        }
        $paid = $this->sessions->settled(array_values(array_unique(array_merge($all, ...array_values($moved)))));
        $n = 0;
        foreach ($due as $r) {
            if ($r->enrollment_id !== null) {
                $n += $this->releaseEnrollment($r, $r->enrollment_id, $dry) ? 1 : 0;

                continue;
            }
            $ids = $bookings[$r->id] ?? [];
            $settled = 0;
            foreach ($ids as $id) {
                $settled += $paid[$id] ?? 0;
                foreach ($moved[$id] ?? [] as $to) {
                    $settled += $paid[$to] ?? 0;
                }
            }
            if ($ids === [] || $settled > 0) {
                if (! $dry) {
                    $r->fill(['deadline' => null])->save(); // pagato (anche in parte): i posti restano
                }

                continue;
            }
            if ($dry) {
                $n++;

                continue;
            }
            $active = array_values(array_filter($this->connection()->table('app.session_bookings')->whereIn('id', $ids)->where('status', 'booked')->pluck('id')->all(), is_string(...)));
            try {
                $this->connection()->transaction(function () use ($active): void {
                    foreach ($active as $id) {
                        $this->sessions->cancelBooking($id); // libera il posto e fa entrare il primo della lista d'attesa
                    }
                });
            } catch (ActivityError) {
                continue;
            }
            $n++;
            $this->expired($r, ['booking' => $r->booking_id, 'seats' => count($ids)], $active === [] ? null : 'Posto liberato', [
                'il pagamento non è arrivato entro il termine, quindi '.(count($ids) > 1 ? 'i posti sono tornati liberi.' : 'il posto è tornato libero.'),
                'Se hai già pagato, scrivi subito alla segreteria'.$this->officeSuffix().'. Se vuoi ancora partecipare, chiedi di nuovo un posto dalla pagina dell\'evento (se ci sono posti) oppure scrivi alla segreteria.',
            ]);
        }

        return $n;
    }

    /**
     * Iscrizione a un corso non pagata entro il termine (release_enrollments del plugin): se dal mese di partenza non è arrivato
     * nulla si cancella, come fa la segreteria dalla scheda del corso; altrimenti resta.
     */
    private function releaseEnrollment(PublicRequest $r, string $enrollmentId, bool $dry): bool
    {
        $e = Enrollment::query()->find($enrollmentId); // un'iscrizione già cancellata qui non si trova
        $e = $e !== null && $e->end_month === null ? $e : null;
        if ($e !== null && $this->enrollmentPaid($e)) {
            if (! $dry) {
                $r->fill(['deadline' => null])->save();
            }

            return false;
        }
        if ($dry) {
            return true;
        }
        if ($e !== null) {
            try {
                $this->cancellation->cancel($e->activity_id, $e->person_id, null, RegistrationCancellation::REFUND, false, null);
            } catch (ActivityError) {
                return false; // per esempio un pagamento online in corso: si riprova al prossimo giro
            }
        }
        $this->expired($r, ['enrollment' => $enrollmentId], $e !== null ? 'Iscrizione annullata' : null, [
            'il pagamento non è arrivato entro il termine, quindi l\'iscrizione al corso è stata annullata.',
            'Se hai già pagato, scrivi subito alla segreteria'.$this->officeSuffix().'. Se vuoi ancora iscriverti, chiedilo di nuovo dalla pagina del corso oppure scrivi alla segreteria.',
        ]);

        return true;
    }

    private function enrollmentPaid(Enrollment $e): bool
    {
        foreach ($this->activities->status($this->activities->find($e->activity_id)) as $s) {
            if ($s['person_id'] !== $e->person_id) {
                continue;
            }
            foreach ($s['summary']['months'] as $m) {
                if ($m['month'] >= $e->start_month && $m['paid'] > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Chiude una richiesta scaduta senza pagamento; dei dati del modulo resta solo l'email. Con $subject null nessuna email
     * (i posti erano già stati liberati).
     *
     * @param  array<string, bool|float|int|string|null>  $details
     * @param  list<string>  $lines
     */
    private function expired(PublicRequest $r, array $details, ?string $subject, array $lines): void
    {
        $email = $r->field('email');
        $r->fill(['status' => 'expired', 'deadline' => null, 'applicant' => ['email' => $email]])->save();
        $this->audit->record('public_request.released', 'app.public_requests', $r->id, ['activity' => $r->activity_id] + $details);
        if ($subject !== null) {
            $name = $this->connection()->table('app.activities')->where('id', $r->activity_id)->value('name');
            $this->mail($email, $subject.(is_string($name) ? ': '.$name : ''), 'Ciao,', $lines);
        }
    }

    /**
     * Lavora una richiesta confermata (stato «approval», preso con il blocco della riga): prenota tutti, oppure la lascia alla
     * segreteria, oppure la chiude con l'email del motivo. $reviewed: è la segreteria ad approvare.
     *
     * @return Outcome
     */
    private function process(string $id, bool $reviewed, ?string $userId): array
    {
        return $this->connection()->transaction(function () use ($id, $reviewed, $userId): array {
            $row = Str::isUuid($id) ? PublicRequest::query()->whereKey($id)->lockForUpdate()->first() : null;
            if ($row === null || $row->status !== 'approval') {
                return ['ok' => false, 'message' => 'Richiesta non trovata o già gestita.', 'status' => $row === null ? '' : $row->status];
            }
            $a = Activity::query()->find($row->activity_id);
            if ($row->session_id === null) {
                return $this->enrollGuest($row, $a, $reviewed, $userId);
            }
            $s = ActivitySession::query()->find($row->session_id);
            if ($a === null || $s === null || $s->cancelled_at !== null || ! self::bookable($s->session_date->format('Y-m-d'), $s->end_date?->format('Y-m-d'))) {
                return $this->fail($row, 'rejected', self::GONE, $reviewed, $userId);
            }
            $people = $this->people($row);
            $free = $this->sessions->freeSeats($s);
            if ($free !== null && $free < count($people)) {
                return $this->fail($row, 'expired', count($people) > 1 ? self::FULL_GROUP : self::FULL, $reviewed, $userId);
            }
            $known = [];
            $names = [];
            $differs = [];
            foreach ($people as $i => $p) {
                $card = $this->guests->byTaxCode($p['tax_code']);
                if ($card === null) {
                    continue;
                }
                if ($card['type'] !== MemberType::Guest->value) {
                    return $this->memberTaxCode($row, $a, $card, $reviewed);
                }
                $known[$i] = $card;
                $names[$card['id']] = trim($card['first_name'].' '.$card['last_name']);
                if (! $reviewed && ! self::samePerson($card, $p)) {
                    $differs[] = $names[$card['id']];
                }
            }
            if ($differs !== []) {
                return $this->holdForOffice($row, $a, 'Il codice fiscale è già in anagrafica, ma nome, cognome o data di nascita sono diversi da quelli della scheda ('.MailText::plain(implode(', ', $differs)).').',
                    'Se i dati sono della stessa persona approvala (si userà la scheda esistente), altrimenti rifiutala.');
            }
            // Il motivo esatto si scrive solo a chi è quella persona, cioè se l'unica scheda già in anagrafica è la sua e ha la sua
            // email: altrimenti si direbbe a un estraneo che quel codice fiscale è conosciuto.
            $first = $known[0] ?? null;
            $own = $first !== null && count($known) === 1 && $first['email'] !== null && Str::lower($first['email']) === $people[0]['email'];
            $over = $this->overLimit($a, array_keys($names));
            if ($over !== []) {
                $reason = 'Ha raggiunto il limite di partecipazioni da ospite ed è da invitare ad associarsi: '.self::overText($over, $names).'.';
                if ($reviewed) {
                    return ['ok' => false, 'status' => 'approval', 'message' => $reason.' Rifiuta la richiesta, oppure iscrivi la persona come socio.'];
                }
                if ($own) {
                    return $this->fail($row, 'rejected', 'Hai già partecipato '.self::timesText(max($over)).' come ospite: per continuare devi diventare socio. Rivolgiti alla segreteria'.$this->officeSuffix().'.', false, $userId);
                }

                return $this->holdForOffice($row, $a, MailText::plain($reason), 'Contatta la persona per proporle di associarsi, oppure rifiuta la richiesta.');
            }
            try {
                // Tutti o nessuno: se una prenotazione non riesce non restano né le altre né le schede appena create.
                $bookings = $this->connection()->transaction(function () use ($people, $known, $s, $userId): array {
                    $payer = null;
                    $out = [];
                    foreach ($people as $i => $p) {
                        $personId = isset($known[$i]) ? $known[$i]['id'] : $this->guests->create($p, $payer);
                        $out[] = $this->sessions->book($s->id, $personId, null, false, $userId, $payer);
                        $payer ??= $personId; // il contributo di tutti è a carico di chi ha scritto
                    }

                    return $out;
                });
            } catch (PeopleError $e) {
                // Dati non registrabili come ospite (per esempio un codice fiscale appena registrato da altri): decide la segreteria.
                return $this->notRegistered($row, $a, $e, $reviewed);
            } catch (ActivityError $e) {
                return $this->fail($row, 'expired', 'Ci dispiace, non è stato possibile completare la prenotazione'.($known === [] || $own ? ' ('.$e->getMessage().')' : '').'. Scrivi alla segreteria'.$this->officeSuffix().'.',
                    $reviewed, $userId, $e->getMessage());
            }
            $fee = 0;
            $others = [];
            foreach ($bookings as $i => $b) {
                $fee += $b->fee_due_cents;
                if ($i > 0) {
                    $others[] = ['org_id' => $this->context->require()->id, 'request_id' => $row->id, 'seat' => $i, 'person_id' => $b->person_id, 'booking_id' => $b->id];
                }
            }
            $seats = count($bookings);
            $hours = $a->hold_hours ?? self::PAY_HOURS;
            $deadline = $fee > 0 ? CarbonImmutable::now()->addHours($hours) : null;
            $row->fill(['status' => 'booked', 'person_id' => $bookings[0]->person_id, 'booking_id' => $bookings[0]->id, 'deadline' => $deadline, 'decided_at' => now(), 'decided_by' => $userId,
                'applicant' => array_diff_key($row->applicant, self::CARD_DATA)])->save();
            if ($others !== []) {
                $this->connection()->table('app.public_request_people')->insert($others);
            }
            $this->audit->record('public_request.booked', 'app.public_requests', $row->id, ['activity' => $a->id, 'booking' => $bookings[0]->id, 'seats' => $seats, 'fee' => $fee, 'reviewed' => $reviewed]);
            $this->bookedMail($row, $a, $s, $seats, $fee, $hours, $deadline);

            if ($reviewed) {
                return ['ok' => true, 'status' => 'booked', 'message' => 'Richiesta approvata: '.($seats > 1 ? $seats.' persone sono prenotate come ospiti e chi ha scritto' : 'la persona è prenotata come ospite e')
                    .' ha ricevuto l\'email'.($fee > 0 ? ' con come pagare.' : ' di conferma.')];
            }

            return ['ok' => true, 'status' => 'booked', 'message' => $fee > 0 ? 'Prenotazione registrata: ti abbiamo scritto come pagare.' : 'Prenotazione confermata: ti abbiamo scritto un\'email di riepilogo.'];
        });
    }

    /**
     * Iscrive al corso chi l'ha chiesto, come ospite, dal mese in corso (o dal primo del corso se comincia dopo): dal plugin,
     * enroll_request. Solo dopo l'approvazione della segreteria.
     *
     * @return Outcome
     */
    private function enrollGuest(PublicRequest $row, ?Activity $a, bool $reviewed, ?string $userId): array
    {
        $month = $a !== null && $a->kind === ActivityKind::Course ? $this->courseMonth($a) : null;
        if ($a === null || $month === null) {
            return $this->fail($row, 'rejected', self::COURSE_GONE, $reviewed, $userId);
        }
        if (! $reviewed) {
            return ['ok' => true, 'status' => 'approval', 'message' => self::REVIEW];
        }
        $p = $this->people($row)[0];
        $known = $this->guests->byTaxCode($p['tax_code']);
        if ($known !== null && $known['type'] !== MemberType::Guest->value) {
            return $this->memberTaxCode($row, $a, $known, true);
        }
        try {
            $enrollment = $this->connection()->transaction(fn (): Enrollment => $this->activities->enroll($a->id, $known !== null ? $known['id'] : $this->guests->create($p), $month));
        } catch (PeopleError $e) {
            return $this->notRegistered($row, $a, $e, true);
        } catch (ActivityError $e) {
            return $this->fail($row, 'expired', 'Ci dispiace, non è stato possibile completare l\'iscrizione'.($known === null ? ' ('.$e->getMessage().')' : '').'. Scrivi alla segreteria'.$this->officeSuffix().'.',
                true, $userId, $e->getMessage());
        }
        // Il turno fisso chiesto si assegna se è ancora libero; altrimenti si sceglie dalla scheda del corso.
        $slotNote = '';
        $slot = null;
        $pick = $this->slotsOpen($a) ? CourseSlots::parse($row->field('slot')) : null;
        if ($pick !== null) {
            try {
                $this->slots->assign($a, $enrollment->person_id, $pick[0], $pick[1], CourseSlots::enrollFrom($month, self::today()), null, null, $userId);
                $slot = $this->slotLabel($a, $row->field('slot'));
            } catch (ActivityError) {
                $slotNote = ' Il turno chiesto non è più libero: assegnalo dalla scheda del corso.';
            }
        }
        $fee = $this->firstDue($a, $enrollment->person_id, $month);
        $hours = $a->hold_hours ?? self::PAY_HOURS;
        $deadline = $fee > 0 ? CarbonImmutable::now()->addHours($hours) : null;
        $row->fill(['status' => 'booked', 'person_id' => $enrollment->person_id, 'enrollment_id' => $enrollment->id, 'deadline' => $deadline, 'decided_at' => now(), 'decided_by' => $userId,
            'applicant' => array_diff_key($row->applicant, self::CARD_DATA)])->save();
        $this->audit->record('public_request.enrolled', 'app.public_requests', $row->id, ['activity' => $a->id, 'enrollment' => $enrollment->id, 'month' => $month, 'fee' => $fee]);
        $lines = ['la tua richiesta di iscrizione al corso «'.MailText::plain($a->name).'» è stata approvata: sei iscritto dal mese di '.mb_strtolower(ActivityService::monthLabel($month)).($slot !== null ? ', turno '.$slot : '').'.'];
        if ($fee > 0 && $deadline !== null) {
            $lines = [...$lines, ...$this->payLines($a, $row, $fee, $hours, $deadline, 'confermare l\'iscrizione', 'l\'iscrizione viene annullata')];
        } elseif ($this->sessions->previewFee($a, true) > 0) {
            $lines[] = 'Per il contributo scrivi alla segreteria'.$this->officeSuffix().'.';
        }
        $lines[] = 'Per ritirarti o per qualsiasi dubbio scrivi alla segreteria'.$this->officeSuffix().'.';
        $this->mail($row->field('email'), 'Iscrizione: '.$a->name, 'Ciao '.MailText::plain($row->field('first_name')).',', $lines);

        return ['ok' => true, 'status' => 'booked', 'message' => 'Richiesta approvata: la persona è iscritta al corso come ospite e ha ricevuto l\'email'.($fee > 0 ? ' con come pagare.' : ' di conferma.').$slotNote];
    }

    /** Quanto deve per il primo mese chi si è appena iscritto (course_month_fee del plugin): in proporzione, se il corso lo prevede. */
    private function firstDue(Activity $a, string $personId, string $month): int
    {
        foreach ($this->activities->status($a) as $s) {
            if ($s['person_id'] !== $personId) {
                continue;
            }
            foreach ($s['summary']['months'] as $m) {
                if ($m['month'] === $month) {
                    return $m['missing'];
                }
            }
            $next = $s['summary']['upcoming'];
            if ($next !== null && $next['month'] === $month) {
                return $next['fee'];
            }

            // Corso che comincia più avanti: si paga in anticipo il primo mese; a lezioni il dovuto si conosce solo allora.
            return $month > self::month() && $a->billing !== Billing::Lessons ? $s['fee'] : 0;
        }

        return 0;
    }

    /**
     * Chiude la richiesta con il motivo, scritto a chi l'ha fatta; dei dati del modulo resta solo l'email. Con $reason il motivo
     * preciso lo legge la segreteria che approva.
     *
     * @return Outcome
     */
    private function fail(PublicRequest $row, string $status, string $text, bool $reviewed, ?string $userId, ?string $reason = null): array
    {
        $email = $row->field('email');
        $row->fill(['status' => $status, 'decided_at' => now(), 'decided_by' => $userId, 'applicant' => ['email' => $email]])->save();
        $this->audit->record('public_request.'.$status, 'app.public_requests', $row->id, ['activity' => $row->activity_id]);
        $this->mail($email, 'Richiesta non accolta', 'Ciao,', [$text]);

        return ['ok' => false, 'status' => $status, 'message' => $reviewed ? 'La richiesta non si può più accogliere e la persona è stata avvisata: '.($reason ?? $text) : $text];
    }

    /**
     * Una persona non si può registrare come ospite: se approva la segreteria legge il motivo, altrimenti la richiesta passa a lei.
     *
     * @return Outcome
     */
    private function notRegistered(PublicRequest $row, Activity $a, PeopleError $e, bool $reviewed): array
    {
        if ($reviewed) {
            return ['ok' => false, 'message' => 'Non è stato possibile registrare l\'ospite: '.implode(' ', $e->messages), 'status' => 'approval'];
        }

        return $this->holdForOffice($row, $a, 'Non è stato possibile registrare la persona come ospite.', 'Controlla i dati e approvala, oppure rifiutala.');
    }

    /**
     * Il codice fiscale è quello di un socio: chi ha chiesto non lo viene a sapere (stesso esito di una richiesta da esaminare);
     * la segreteria riceve l'avviso con il nome del socio. Se è la segreteria ad approvare, la richiesta resta in attesa.
     *
     * @param  KnownPerson  $member
     * @return Outcome
     */
    private function memberTaxCode(PublicRequest $row, Activity $activity, array $member, bool $reviewed): array
    {
        $name = trim($member['first_name'].' '.$member['last_name']);
        if ($reviewed) {
            $course = $activity->kind === ActivityKind::Course;

            return ['ok' => false, 'status' => 'approval', 'message' => 'Il codice fiscale indicato è quello del socio '.$name.': non si può '.($course ? 'iscrivere' : 'prenotare')
                .' come ospite. Rifiuta la richiesta, oppure '.($course ? 'iscrivi' : 'prenota').' il socio dalla sua scheda.'];
        }
        $this->audit->record('public_request.member_tax_code', 'app.public_requests', $row->id, ['activity' => $activity->id, 'person_id' => $member['id']]);
        $this->staffMail($activity, 'Richiesta di partecipazione da verificare: '.$activity->name, [
            'è arrivata una richiesta di partecipazione a «'.MailText::plain($activity->name).'» ('.self::seatsText($row->seats).') con il codice fiscale del socio '.MailText::plain($name).'.',
            'Non è stata prenotata e a chi l\'ha inviata non è stato detto il motivo. Rifiutala, oppure contatta il socio: i soci prenotano dalla propria area.',
        ]);
        $this->reviewNotice($row, $activity->name);

        return ['ok' => true, 'status' => 'approval', 'message' => self::REVIEW];
    }

    /**
     * La richiesta resta alla segreteria, che legge perché ($reason) e cosa fare ($advice); chi scrive legge lo stesso testo di
     * una richiesta da approvare.
     *
     * @return Outcome
     */
    private function holdForOffice(PublicRequest $row, Activity $activity, string $reason, string $advice): array
    {
        $this->audit->record('public_request.held', 'app.public_requests', $row->id, ['activity' => $activity->id]);
        $this->staffMail($activity, 'Richiesta di partecipazione da verificare: '.$activity->name, [
            'è arrivata una richiesta di partecipazione a «'.MailText::plain($activity->name).'» ('.self::seatsText($row->seats).'). '.$reason,
            'Non è stata prenotata. '.$advice,
        ]);
        $this->reviewNotice($row, $activity->name);

        return ['ok' => true, 'status' => 'approval', 'message' => self::REVIEW];
    }

    /** A chi ha chiesto: richiesta confermata, la segreteria risponde (lo stesso testo per qualunque motivo). */
    private function reviewNotice(PublicRequest $row, string $activity): void
    {
        $this->mail($row->field('email'), 'Richiesta ricevuta: '.$activity, 'Ciao '.MailText::plain($row->field('first_name')).',', [
            'abbiamo confermato la tua richiesta per «'.MailText::plain($activity).'». La segreteria la esamina e ti scrive appena è approvata.',
            'Per qualsiasi dubbio scrivi alla segreteria'.$this->officeSuffix().'.',
        ]);
    }

    private function bookedMail(PublicRequest $row, Activity $a, ActivitySession $s, int $seats, int $fee, int $hours, ?CarbonImmutable $deadline): void
    {
        $when = $s->session_date->format('d/m/Y').($s->start_time !== null ? ' alle '.substr($s->start_time, 0, 5) : '');
        $what = '«'.MailText::plain($a->name).'» del '.$when;
        $lines = [$seats > 1 ? 'i '.$seats.' posti che hai chiesto per '.$what.' sono prenotati.' : 'il tuo posto per '.$what.' è prenotato.'];
        if ($fee > 0 && $deadline !== null) {
            $lines = [...$lines, ...$this->payLines($a, $row, $fee, $hours, $deadline, $seats > 1 ? 'confermare i posti' : 'confermare il posto', $seats > 1 ? 'i posti tornano liberi' : 'il posto torna libero')];
        }
        $lines[] = 'Per disdire scrivi alla segreteria'.$this->officeSuffix().'.';
        $this->mail($row->field('email'), 'Prenotazione: '.$a->name, 'Ciao '.MailText::plain($row->field('first_name')).',', $lines);
    }

    /**
     * Quanto, entro quando e come pagare (pay_steps del plugin): $goal cosa si conferma, $otherwise cosa succede senza pagamento.
     * Con il bonifico attivo i due passi e le coordinate dell'associazione, altrimenti si chiedono alla segreteria.
     *
     * @return list<string>
     */
    private function payLines(Activity $a, PublicRequest $row, int $fee, int $hours, CarbonImmutable $deadline, string $goal, string $otherwise): array
    {
        $until = $deadline->setTimezone('Europe/Rome');
        $within = 'entro '.($hours === 1 ? '1 ora' : $hours.' ore').' (cioè entro il '.$until->format('d/m/Y').' alle '.$until->format('H:i').')';
        $tag = '«'.MailText::plain($a->name.' – '.$row->field('last_name')).'»';
        if (! $this->bank->enabled()) {
            return ['Il contributo è di '.Money::format($fee).'. Per '.$goal.' versalo '.$within.': per i dati del bonifico scrivi alla segreteria'.$this->officeSuffix()
                .', indicando '.$tag.'. Se il pagamento non arriva in tempo '.$otherwise.'.'];
        }

        return [
            'Per '.$goal.':',
            '1. fai un bonifico istantaneo di '.Money::format($fee).' con i dati qui sotto;',
            '2. '.$within.' manda la ricevuta del bonifico alla segreteria'.$this->officeSuffix().' scrivendo '.$tag.'.',
            'Se la ricevuta non arriva in tempo '.$otherwise.'.',
            ...$this->bank->lines(MailText::plain(BankTransfer::reason($row->field('last_name'), $row->field('first_name'), [$a->name]))),
        ];
    }

    /**
     * Chi riceve gli avvisi di una richiesta (staff_recipients del plugin): la segreteria e il referente dell'attività, se ha
     * un'email valida e diversa. Ognuno riceve la sua email, senza vedere l'indirizzo dell'altro.
     *
     * @return list<string>
     */
    private function staffRecipients(Activity $a): array
    {
        $office = $this->contacts->email();
        $contact = $a->instructor_person_id === null ? null : $this->connection()->table('app.people')->where('id', $a->instructor_person_id)
            ->whereNull('deleted_at')->whereNull('anonymized_at')->whereNull('left_on')->value('email');
        $out = $office === null ? [] : [$office];
        if (is_string($contact) && filter_var($contact, FILTER_VALIDATE_EMAIL) !== false && Str::lower($contact) !== Str::lower($office ?? '')) {
            $out[] = $contact;
        }

        return $out;
    }

    /** @param  list<string>  $lines */
    private function staffMail(Activity $a, string $subject, array $lines): void
    {
        $app = config('app.url');
        foreach ($this->staffRecipients($a) as $to) {
            $this->mail($to, $subject, 'Ciao,', $lines, (is_string($app) ? rtrim($app, '/') : '').'/gestionale/attivita/richieste-dal-sito');
        }
    }

    /** @param  list<string>  $lines */
    private function mail(string $to, string $subject, string $greeting, array $lines, ?string $action = null): void
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        try {
            ['name' => $org] = $this->sessions->orgForMail();
            Notification::route('mail', $to)->notify(new PublicRequestMail($subject, $greeting, $lines, $org, $action));
        } catch (Throwable $e) {
            report($e); // la richiesta è registrata: un errore di posta non la annulla
        }
    }

    /**
     * Le altre persone indicate nel modulo, controllate (dal plugin, create): ognuna con nome, cognome, data di nascita e codice
     * fiscale; i minorenni e gli altri adulti solo con la dichiarazione di chi scrive. Le righe del tutto vuote non contano.
     *
     * @param  array<string, mixed>  $person  i dati arrivati dal modulo
     * @return array{errors: list<string>, people: list<array{first_name: string, last_name: string, birth_date: string, tax_code: string, minor: bool}>, minor: bool, adults: int}
     */
    private function companions(array $person, string $writerTaxCode, int $maxSeats, bool $course): array
    {
        $errors = [];
        $people = [];
        $minor = false;
        $taxes = [$writerTaxCode];
        $n = 0;
        foreach (is_array($person['companions'] ?? null) ? $person['companions'] : [] as $given) {
            $n++;
            ['valid' => $valid, 'minor' => $young, 'applicant' => $p] = $this->guests->checkCompanion(is_array($given) ? $given : []);
            if ($p['first_name'].$p['last_name'].$p['tax_code'].$p['birth_date'] === '') {
                continue;
            }
            if (! $valid) {
                $errors[] = 'Altra persona '.$n.': servono nome, cognome, data di nascita e codice fiscale validi.';

                continue;
            }
            $minor = $minor || $young;
            $taxes[] = $p['tax_code'];
            $people[] = ['first_name' => $p['first_name'], 'last_name' => $p['last_name'], 'birth_date' => $p['birth_date'], 'tax_code' => $p['tax_code'], 'minor' => $young];
        }
        if ($course) {
            $one = 'L\'iscrizione a un corso si chiede dal sito per una persona sola, maggiorenne: per le altre persone rivolgiti alla segreteria.';

            return ['errors' => $people !== [] || $errors !== [] ? [$one] : [], 'people' => [], 'minor' => false, 'adults' => 0];
        }
        if (1 + count($people) > $maxSeats) {
            $errors[] = $maxSeats === 1 ? 'Per questo evento si può chiedere un posto per volta.' : 'Per questo evento si possono chiedere al massimo '.$maxSeats.' posti per volta.';
        }
        if ($minor && ($person['guardian_ok'] ?? null) !== true) {
            $errors[] = 'Spunta la casella con cui dichiari di essere genitore o tutore dei minorenni indicati.';
        }
        $adults = count(array_filter($people, static fn (array $p): bool => ! $p['minor']));
        if ($adults > 0 && ($person['adults_ok'] ?? null) !== true) {
            $errors[] = 'Spunta la casella con cui dichiari che gli altri adulti indicati hanno letto l\'informativa sulla privacy.';
        }
        if (count($taxes) !== count(array_unique($taxes))) {
            $errors[] = 'Lo stesso codice fiscale compare due volte: controlla i dati.';
        }

        return ['errors' => $errors, 'people' => $people, 'minor' => $minor, 'adults' => $adults];
    }

    /**
     * Tutte le persone della richiesta, chi ha scritto per primo; per le altre il cellulare è il suo (gli ospiti devono averne uno).
     *
     * @return non-empty-list<SiteApplicant>
     */
    private function people(PublicRequest $row): array
    {
        $out = [[
            'first_name' => $row->field('first_name'), 'last_name' => $row->field('last_name'), 'email' => $row->field('email'),
            'phone' => $row->field('phone'), 'tax_code' => $row->field('tax_code'), 'birth_date' => $row->field('birth_date'),
            'birth_place' => $row->field('birth_place'), 'address' => $row->field('address'), 'zip' => $row->field('zip'), 'city' => $row->field('city'), 'province' => $row->field('province'),
        ]];
        foreach ($row->companions() as $p) {
            $out[] = ['first_name' => $p['first_name'], 'last_name' => $p['last_name'], 'email' => '', 'phone' => $row->field('phone'), 'tax_code' => $p['tax_code'], 'birth_date' => $p['birth_date']];
        }

        return $out;
    }

    /**
     * Tra questi ospiti, quelli che hanno raggiunto il limite di partecipazioni (la soglia di «Ospiti da invitare») e devono
     * associarsi: id => partecipazioni, cioè prenotazioni attive a date non annullate e corsi (participation_counts del plugin).
     * Nessuno se il limite è spento o se per gli ospiti il contributo è più alto che per i soci (must_join).
     *
     * @param  list<string>  $guestIds
     * @return array<string, int>
     */
    private function overLimit(Activity $a, array $guestIds): array
    {
        $limit = $this->invites->limit();
        if ($limit === 0 || $guestIds === [] || $this->sessions->previewFee($a, true) > $this->sessions->previewFee($a, false)) {
            return [];
        }
        $c = $this->connection();
        $booked = $c->table('app.session_bookings as b')->join('app.activity_sessions as s', 's.id', '=', 'b.session_id')
            ->where('b.status', 'booked')->whereNull('s.cancelled_at')->whereIn('b.person_id', $guestIds)->pluck('b.person_id')->all();
        $enrolled = $c->table('app.enrollments')->whereNull('cancelled_at')->whereIn('person_id', $guestIds)->pluck('person_id')->all();
        $counts = [];
        foreach ([...array_values($booked), ...array_values($enrolled)] as $id) {
            if (is_string($id)) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return array_filter($counts, static fn (int $n): bool => $n >= $limit);
    }

    /**
     * «Mario Bianchi (3 volte), …» per la segreteria.
     *
     * @param  array<string, int>  $over
     * @param  array<string, string>  $names
     */
    private static function overText(array $over, array $names): string
    {
        $out = [];
        foreach ($over as $id => $n) {
            $out[] = ($names[$id] ?? '').' ('.self::timesText($n).')';
        }

        return implode(', ', $out);
    }

    /** Posti al massimo per una richiesta di questo evento (activities.site_max_seats; 0 = il limite generale). */
    private static function maxSeats(Activity $a): int
    {
        $own = $a->getAttribute('site_max_seats');

        return is_numeric($own) && (int) $own > 0 ? min(self::MAX_SEATS, (int) $own) : self::MAX_SEATS;
    }

    /**
     * Da che mese parte l'iscrizione chiesta adesso: il mese in corso, o il primo del corso se comincia dopo. null = non si può
     * chiedere (corso archiviato, finito, o fuori dal suo anno delle attività).
     */
    private function courseMonth(Activity $a): ?string
    {
        if ($a->archived_at !== null || ($a->ends_on !== null && $a->ends_on->format('Y-m-d') < self::today())) {
            return null;
        }
        $months = $this->activities->year($a)['months'];
        $month = max(self::month(), $a->firstMonth() ?? $months[0]);

        return in_array($month, $months, true) ? $month : null;
    }

    /** Il corso a turno fisso fa scegliere il turno nella richiesta (con l'interruttore dei turni acceso), come dall'area soci. */
    private function slotsOpen(Activity $a): bool
    {
        return CourseSlotService::fixed($a) && $this->features->enabled(Feature::Shifts);
    }

    /**
     * Il turno scelto nel modulo, se è tra quelli del corso e ha ancora posto; null = sceglie la segreteria.
     *
     * @param  list<array{key: string, label: string, left: int}>  $slots
     */
    private function chosenSlot(array $slots, ?string $key): ?string
    {
        if ($key === null || $key === '' || $slots === []) {
            return null;
        }
        foreach ($slots as $s) {
            if ($s['key'] === $key && $s['left'] > 0) {
                return $key;
            }
        }

        throw new ActivityError('Il turno scelto non ha più posto: scegline un altro.');
    }

    /** «giovedì 10:30–11:00» del turno chiesto, o null. */
    private function slotLabel(Activity $a, string $key): ?string
    {
        $pick = CourseSlotService::fixed($a) ? CourseSlots::parse($key) : null;

        return $pick === null ? null : CourseSlots::label($pick[0], $pick[1], CourseSlots::addMinutes($pick[1], $a->slot_minutes));
    }

    private static function seatsText(int $n): string
    {
        return $n === 1 ? '1 posto' : $n.' posti';
    }

    private static function timesText(int $n): string
    {
        return $n === 1 ? '1 volta' : $n.' volte';
    }

    private static function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private static function month(): string
    {
        return now('Europe/Rome')->format('Y-m');
    }

    /**
     * Le date future, non annullate e con posto, in una sola query con il conteggio dei prenotati.
     *
     * @return list<OpenDate>
     */
    private function openDates(Activity $a): array
    {
        $rows = $this->connection()->table('app.activity_sessions as s')
            ->where('s.activity_id', $a->id)->whereNull('s.cancelled_at')->where('s.session_date', '>=', now('Europe/Rome')->toDateString())
            ->orderBy('s.session_date')->orderBy('s.start_time')->limit(PublicActivities::MAX_SESSIONS)
            ->selectRaw("s.id, s.session_date::text AS day, s.end_date::text AS end_day, s.start_time, s.end_time, s.capacity,
                (SELECT count(*) FROM app.session_bookings b WHERE b.session_id = s.id AND b.status = 'booked') AS booked")
            ->get();
        $single = $a->slot_mode === 'single';
        $out = [];
        foreach ($rows as $r) {
            $day = is_string($r->day ?? null) ? $r->day : '';
            if (! is_string($r->id ?? null) || ! self::bookable($day, is_string($r->end_day ?? null) ? $r->end_day : null)) {
                continue;
            }
            $free = SessionRules::free(is_numeric($r->capacity ?? null) ? (int) $r->capacity : null, is_numeric($r->booked ?? null) ? (int) $r->booked : 0, $single);
            if ($free === 0) {
                continue;
            }
            $out[] = [
                'session_id' => $r->id,
                'date' => $day,
                'start' => is_string($r->start_time ?? null) ? substr($r->start_time, 0, 5) : null,
                'end' => is_string($r->end_time ?? null) ? substr($r->end_time, 0, 5) : null,
                'free' => $free,
            ];
        }

        return $out;
    }

    /** Prenotabile dal sito (come online_bookable del plugin): da oggi; una data di più giorni solo prima che cominci. */
    private static function bookable(string $day, ?string $endDay): bool
    {
        $today = now('Europe/Rome')->toDateString();

        return $endDay !== null && $endDay !== $day ? $day > $today : $day >= $today;
    }

    /** Richieste che contano per il tetto: da approvare e da confermare finché il collegamento vale. */
    private function openCount(): int
    {
        return $this->connection()->table('app.public_requests')
            ->where(static fn (QueryBuilder $q): QueryBuilder => $q->where('status', 'approval')
                ->orWhere(static fn (QueryBuilder $n): QueryBuilder => $n->where('status', 'new')->where('created_at', '>', now()->subHours(self::CONFIRM_HOURS))))
            ->count();
    }

    private function countDropped(string $why): void
    {
        $this->limiter->increment($this->droppedKey($why), self::DROPPED_SECONDS); // solo un contatore: nessuna riga nel registro, un invio ripetuto lo riempirebbe
    }

    private function droppedKey(string $why): string
    {
        return 'public-request-dropped:'.$why.':'.$this->context->require()->id;
    }

    private function attempts(string $key): int
    {
        $n = $this->limiter->attempts($key);

        return is_numeric($n) ? (int) $n : 0;
    }

    private function max(): int
    {
        return max(1, min(10000, $this->settings->int(self::MAX, self::MAX_DEFAULT)));
    }

    private function officeSuffix(): string
    {
        $office = $this->contacts->email();

        return $office !== null ? ' ('.$office.')' : '';
    }

    private static function result(string $status): string
    {
        return match ($status) {
            'booked' => self::BOOKED,
            'approval' => self::PENDING,
            default => self::INVALID,
        };
    }

    /**
     * La persona della richiesta è quella della scheda con lo stesso codice fiscale? Nome e cognome senza badare a maiuscole,
     * spazi e accenti e, se la scheda ha la data di nascita, anche quella (EventRequestRules::same_person del plugin).
     *
     * @param  KnownPerson  $card
     * @param  SiteApplicant  $given
     */
    private static function samePerson(array $card, array $given): bool
    {
        return self::nameKey($card['first_name']) === self::nameKey($given['first_name'])
            && self::nameKey($card['last_name']) === self::nameKey($given['last_name'])
            && ($card['birth_date'] === null || $card['birth_date'] === substr($given['birth_date'], 0, 10));
    }

    private static function nameKey(string $s): string
    {
        $s = strtr(mb_strtolower(trim($s), 'UTF-8'), [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n', 'ß' => 'ss',
        ]);

        return (string) preg_replace('/[^a-z0-9]+/', '', $s);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
