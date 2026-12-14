<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Attivita\Mail\PublicRequestMail;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Models\PublicRequest;
use App\Modules\Attivita\Rules\SessionRules;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Money;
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
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Richieste di posto dal sito per chi non è socio (dal plugin, EventRequests; fase 1: eventi con date, una persona). Il Sito
 * mostra il modulo e manda il collegamento di conferma; qui si registra la richiesta, la si conferma, la si prenota da sola o la
 * si mette nella coda della segreteria, e il lavoro orario libera i posti non pagati e cancella le richieste vecchie.
 *
 * Come il plugin: chi scrive non scopre mai se un codice fiscale è di un socio (stesso esito di una richiesta da esaminare);
 * una scheda di ospite con lo stesso codice fiscale ma altri dati non si riusa senza la segreteria; nel registro solo id e
 * conteggi, mai dati personali.
 *
 * @phpstan-import-type Opening from PublicRequests
 * @phpstan-import-type OpenDate from PublicRequests
 *
 * @phpstan-type Outcome array{ok: bool, message: string, status: string}
 * @phpstan-type QueueRow array{id: string, activity_id: string, activity: string, date: string, name: string, email: string, phone: string, since: string, member: string|null, differs: string|null}
 */
final readonly class PublicRequestService implements PublicRequests
{
    /** Impostazione dell'ente: richieste al massimo in coda (da approvare e da confermare nelle ultime 24 ore). */
    public const MAX = 'attivita.public_requests_max';

    public const MAX_DEFAULT = 50;

    /** Ore per aprire il collegamento dell'email. */
    public const CONFIRM_HOURS = 24;

    /** Giorni dopo cui si cancellano le richieste non approvate e quelle chiuse (contengono dati personali). */
    public const KEEP_DAYS = 30;

    /** Posti chiesti al massimo da una stessa email nelle ultime 24 ore. */
    public const SEATS_PER_EMAIL = 10;

    /** Ore per pagare quando l'evento non ha le sue (activities.hold_hours). */
    public const PAY_HOURS = 24;

    /** Il collegamento arriva dall'indirizzo: solo questi caratteri, prima di calcolarne l'impronta. */
    private const TOKEN_FORMAT = '/^[A-Za-z0-9_-]{16,200}$/';

    private const FIELDS = ['tax_code', 'birth_date'];

    private const CLOSED = 'Per questa attività non si può chiedere un posto dal sito.';

    private const NO_DATES = 'In questo momento non ci sono date con posti liberi.';

    private const GONE = 'Ci dispiace, la data che hai chiesto non è più disponibile. Guarda il calendario degli eventi sul sito.';

    private const FULL = 'Ci dispiace, i posti per questa data sono esauriti. Puoi scegliere un\'altra data o scrivere alla segreteria.';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private Features $features,
        private SessionService $sessions,
        private SiteGuests $guests,
        private OrgContacts $contacts,
        private OrgSettings $settings,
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
        $chosen = null;
        foreach ($open['dates'] as $d) {
            if ($d['session_id'] === $sessionId) {
                $chosen = $d;
            }
        }
        if ($chosen === null || $sessionId === null) {
            throw new ActivityError('Scegli una delle date indicate.');
        }
        ['errors' => $errors, 'applicant' => $applicant] = $this->guests->check($person);
        if ($errors !== []) {
            throw new ActivityError(implode(' ', $errors));
        }
        $note = is_string($person['note'] ?? null) ? mb_substr(trim($person['note']), 0, 500) : '';
        $where = $this->officeSuffix();
        // Coda al tetto: la richiesta non si registra e chi scrive lo legge subito (come queue_refusal del plugin).
        if ($this->openCount() >= $this->max()) {
            throw new ActivityError('In questo momento non possiamo ricevere altre richieste per questa attività: riprova più tardi o scrivi alla segreteria'.$where.'.');
        }
        // Troppi posti dalla stessa email nelle ultime 24 ore (come admit del plugin): si dice apertamente, nessuna richiesta.
        $emailHash = hash('sha256', Str::lower($applicant['email']));
        $seats = PublicRequest::query()->where('email_hash', $emailHash)->where('created_at', '>', now()->subHours(24))->count();
        if ($seats + 1 > self::SEATS_PER_EMAIL) {
            throw new ActivityError('Con questo indirizzo email sono già stati chiesti molti posti nelle ultime 24 ore: per altri posti scrivi alla segreteria'.$where.'.');
        }
        $token = bin2hex(random_bytes(32));
        $row = PublicRequest::query()->create([
            'activity_id' => $activityId,
            'session_id' => $sessionId,
            'applicant' => $applicant + ($note !== '' ? ['note' => $note] : []),
            'email_hash' => $emailHash,
            'token_hash' => hash('sha256', $token),
            'status' => 'new',
        ]);
        // Niente dati personali nel registro.
        $this->audit->record('public_request.created', 'app.public_requests', $row->id, ['activity' => $activityId, 'session' => $sessionId]);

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
        if ($activity !== null && $activity->getAttribute('site_approval') === true) {
            $this->staffMail('Richiesta di partecipazione da approvare: '.$activity->name, [
                'è arrivata una richiesta di partecipazione a «'.MailText::plain($activity->name).'» (1 posto).',
                'Approvala o rifiutala dalle richieste dal sito.',
            ]);
            $this->reviewNotice($row, $activity->name);

            return self::PENDING;
        }

        return self::result($this->process($row->id, false, null)['status']);
    }

    /**
     * Richieste confermate in attesa della segreteria, dalla più vecchia; con l'avviso se il codice fiscale è di un socio o di
     * una scheda con altri dati.
     *
     * @return list<QueueRow>
     */
    public function pending(): array
    {
        $rows = PublicRequest::query()->where('status', 'approval')->orderBy('created_at')->limit(200)->get();
        $names = $this->connection()->table('app.activities')->whereIn('id', $rows->pluck('activity_id')->all())->pluck('name', 'id')->all();
        $dates = $this->connection()->table('app.activity_sessions')->whereIn('id', array_values(array_filter($rows->pluck('session_id')->all(), is_string(...))))
            ->selectRaw('id, session_date::text AS day, start_time')->get()->keyBy('id');
        $out = [];
        foreach ($rows as $r) {
            $s = $r->session_id === null ? null : $dates->get($r->session_id);
            $day = is_object($s) && is_string($s->day ?? null) ? date('d/m/Y', (int) strtotime($s->day)) : '';
            $time = is_object($s) && is_string($s->start_time ?? null) ? ' alle '.substr($s->start_time, 0, 5) : '';
            $known = $this->guests->byTaxCode($r->field('tax_code'));
            $member = $known !== null && $known['type'] !== MemberType::Guest->value ? trim($known['first_name'].' '.$known['last_name']) : null;
            $differs = $known !== null && $member === null && ! self::samePerson($known, $r) ? trim($known['first_name'].' '.$known['last_name']) : null;
            $name = $names[$r->activity_id] ?? '';
            $out[] = [
                'id' => $r->id,
                'activity_id' => $r->activity_id,
                'activity' => is_string($name) ? $name : '',
                'date' => $day.$time,
                'name' => trim($r->field('first_name').' '.$r->field('last_name')),
                'email' => $r->field('email'),
                'phone' => $r->field('phone'),
                'since' => ($r->confirmed_at ?? $r->created_at)->setTimezone('Europe/Rome')->format('d/m/Y H:i'),
                'member' => $member,
                'differs' => $differs,
            ];
        }

        return $out;
    }

    /** Quante richieste aspettano la segreteria. */
    public function pendingCount(): int
    {
        return PublicRequest::query()->where('status', 'approval')->count();
    }

    /** La segreteria approva: si prenota anche con dati diversi da una scheda esistente (si usa quella). */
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
            'purtroppo la tua richiesta di partecipazione non è stata accolta. Per informazioni scrivi alla segreteria'.$this->officeSuffix().'.',
        ]);

        return 'Richiesta rifiutata: chi l\'ha fatta è stato avvisato.';
    }

    /**
     * Lavoro orario: cancella le richieste mai confermate (24 ore) e quelle non approvate dopo 30 giorni, libera i posti non pagati
     * entro il termine e cancella dopo 30 giorni le richieste chiuse (contengono dati personali). Con $dry conta soltanto.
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

    /** Termine di pagamento passato senza nulla incassato: il posto torna libero e chi l'ha chiesto lo legge per email. */
    private function release(bool $dry): int
    {
        $due = PublicRequest::query()->where('status', 'booked')->whereNotNull('deadline')->where('deadline', '<=', now())->orderBy('deadline')->get();
        $paid = $this->sessions->settled(array_values(array_filter($due->pluck('booking_id')->all(), is_string(...))));
        $n = 0;
        foreach ($due as $r) {
            if ($r->booking_id === null || ($paid[$r->booking_id] ?? 0) > 0) {
                if (! $dry) {
                    $r->fill(['deadline' => null])->save(); // pagato (anche in parte): il posto resta
                }

                continue;
            }
            $n++;
            if ($dry) {
                continue;
            }
            $active = $this->connection()->table('app.session_bookings')->where('id', $r->booking_id)->value('status') === 'booked';
            if ($active) {
                try {
                    $this->sessions->cancelBooking($r->booking_id); // libera il posto e fa entrare il primo della lista d'attesa
                } catch (ActivityError) {
                    $n--;

                    continue;
                }
            }
            $email = $r->field('email');
            $r->fill(['status' => 'expired', 'deadline' => null, 'applicant' => ['email' => $email]])->save();
            $this->audit->record('public_request.released', 'app.public_requests', $r->id, ['activity' => $r->activity_id, 'booking' => $r->booking_id]);
            if ($active) {
                $name = $this->connection()->table('app.activities')->where('id', $r->activity_id)->value('name');
                $this->mail($email, 'Posto liberato'.(is_string($name) ? ': '.$name : ''), 'Ciao,', [
                    'il pagamento non è arrivato entro il termine, quindi il posto è tornato libero.',
                    'Se hai già pagato, scrivi subito alla segreteria'.$this->officeSuffix().'. Se vuoi ancora partecipare, chiedi di nuovo un posto dalla pagina dell\'evento (se ci sono posti) oppure scrivi alla segreteria.',
                ]);
            }
        }

        return $n;
    }

    /**
     * Lavora una richiesta confermata (stato «approval», preso con il blocco della riga): prenota, oppure la lascia alla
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
            $s = $row->session_id === null ? null : ActivitySession::query()->find($row->session_id);
            if ($a === null || $s === null || $s->cancelled_at !== null || ! self::bookable($s->session_date->format('Y-m-d'), $s->end_date?->format('Y-m-d'))) {
                return $this->fail($row, 'rejected', self::GONE, $reviewed, $userId);
            }
            if ($this->sessions->freeSeats($s) === 0) {
                return $this->fail($row, 'expired', self::FULL, $reviewed, $userId);
            }
            $known = $this->guests->byTaxCode($row->field('tax_code'));
            if ($known !== null && $known['type'] !== MemberType::Guest->value) {
                return $this->memberTaxCode($row, $a, $known, $reviewed);
            }
            if ($known !== null && ! $reviewed && ! self::samePerson($known, $row)) {
                return $this->holdForOffice($row, $a, trim($known['first_name'].' '.$known['last_name']));
            }
            try {
                $personId = $known['id'] ?? $this->guests->create([
                    'first_name' => $row->field('first_name'), 'last_name' => $row->field('last_name'), 'email' => $row->field('email'),
                    'phone' => $row->field('phone'), 'tax_code' => $row->field('tax_code'), 'birth_date' => $row->field('birth_date'),
                ]);
            } catch (PeopleError $e) {
                // Dati non registrabili come ospite (per esempio un codice fiscale appena registrato da altri): decide la segreteria.
                if ($reviewed) {
                    return ['ok' => false, 'message' => 'Non è stato possibile registrare l\'ospite: '.implode(' ', $e->messages), 'status' => 'approval'];
                }

                return $this->holdForOffice($row, $a, null);
            }
            try {
                $booking = $this->sessions->book($s->id, $personId, null, false, $userId);
            } catch (ActivityError $e) {
                return $this->fail($row, 'expired', 'Ci dispiace, non è stato possibile completare la prenotazione ('.$e->getMessage().'). Scrivi alla segreteria'.$this->officeSuffix().'.', $reviewed, $userId);
            }
            $fee = $booking->fee_due_cents;
            $hours = $a->hold_hours ?? self::PAY_HOURS;
            $deadline = $fee > 0 ? CarbonImmutable::now()->addHours($hours) : null;
            $row->fill(['status' => 'booked', 'person_id' => $personId, 'booking_id' => $booking->id, 'deadline' => $deadline, 'decided_at' => now(), 'decided_by' => $userId])->save();
            $this->audit->record('public_request.booked', 'app.public_requests', $row->id, ['activity' => $a->id, 'booking' => $booking->id, 'fee' => $fee, 'reviewed' => $reviewed]);
            $this->bookedMail($row, $a, $s, $fee, $hours, $deadline);

            if ($reviewed) {
                return ['ok' => true, 'status' => 'booked', 'message' => 'Richiesta approvata: la persona è prenotata come ospite e ha ricevuto l\'email'.($fee > 0 ? ' con come pagare.' : ' di conferma.')];
            }

            return ['ok' => true, 'status' => 'booked', 'message' => $fee > 0 ? 'Prenotazione registrata: ti abbiamo scritto come pagare.' : 'Prenotazione confermata: ti abbiamo scritto un\'email di riepilogo.'];
        });
    }

    /**
     * Chiude la richiesta con il motivo, scritto a chi l'ha fatta; dei dati del modulo resta solo l'email.
     *
     * @return Outcome
     */
    private function fail(PublicRequest $row, string $status, string $text, bool $reviewed, ?string $userId): array
    {
        $email = $row->field('email');
        $row->fill(['status' => $status, 'decided_at' => now(), 'decided_by' => $userId, 'applicant' => ['email' => $email]])->save();
        $this->audit->record('public_request.'.$status, 'app.public_requests', $row->id, ['activity' => $row->activity_id]);
        $this->mail($email, 'Richiesta non accolta', 'Ciao,', [$text]);

        return ['ok' => false, 'status' => $status, 'message' => $reviewed ? 'La richiesta non si può più accogliere e la persona è stata avvisata: '.$text : $text];
    }

    /**
     * Il codice fiscale è quello di un socio: chi ha chiesto non lo viene a sapere (stesso esito di una richiesta da esaminare);
     * la segreteria riceve l'avviso con il nome del socio. Se è la segreteria ad approvare, la richiesta resta in attesa.
     *
     * @param  array{id: string, type: string, first_name: string, last_name: string, birth_date: string|null}  $member
     * @return Outcome
     */
    private function memberTaxCode(PublicRequest $row, Activity $activity, array $member, bool $reviewed): array
    {
        $name = trim($member['first_name'].' '.$member['last_name']);
        if ($reviewed) {
            return ['ok' => false, 'status' => 'approval', 'message' => 'Il codice fiscale indicato è quello del socio '.$name.': non si può prenotare come ospite. Rifiuta la richiesta, oppure prenota il socio dalla sua scheda.'];
        }
        $this->audit->record('public_request.member_tax_code', 'app.public_requests', $row->id, ['activity' => $activity->id, 'person_id' => $member['id']]);
        $this->staffMail('Richiesta di partecipazione da verificare: '.$activity->name, [
            'è arrivata una richiesta di partecipazione a «'.MailText::plain($activity->name).'» (1 posto) con il codice fiscale del socio '.MailText::plain($name).'.',
            'Non è stata prenotata e a chi l\'ha inviata non è stato detto il motivo. Rifiutala, oppure contatta il socio: i soci prenotano dalla propria area.',
        ]);
        $this->reviewNotice($row, $activity->name);

        return ['ok' => true, 'status' => 'approval', 'message' => 'Email confermata. La segreteria esamina la richiesta e ti scrive appena è approvata.'];
    }

    /**
     * Il codice fiscale è di un ospite già in anagrafica ma con altri dati (o la scheda non si può registrare): la richiesta resta
     * alla segreteria; chi scrive legge lo stesso testo di una richiesta da approvare.
     *
     * @return Outcome
     */
    private function holdForOffice(PublicRequest $row, Activity $activity, ?string $existing): array
    {
        $this->audit->record('public_request.held', 'app.public_requests', $row->id, ['activity' => $activity->id]);
        $this->staffMail('Richiesta di partecipazione da verificare: '.$activity->name, [
            'è arrivata una richiesta di partecipazione a «'.MailText::plain($activity->name).'» (1 posto). '.($existing !== null
                ? 'Il codice fiscale è già in anagrafica, ma nome, cognome o data di nascita sono diversi da quelli della scheda ('.MailText::plain($existing).').'
                : 'Non è stato possibile registrare la persona come ospite.'),
            'Non è stata prenotata. Se i dati sono della stessa persona approvala (si userà la scheda esistente), altrimenti rifiutala.',
        ]);
        $this->reviewNotice($row, $activity->name);

        return ['ok' => true, 'status' => 'approval', 'message' => 'Email confermata. La segreteria esamina la richiesta e ti scrive appena è approvata.'];
    }

    /** A chi ha chiesto: richiesta confermata, la segreteria risponde (lo stesso testo per qualunque motivo). */
    private function reviewNotice(PublicRequest $row, string $activity): void
    {
        $this->mail($row->field('email'), 'Richiesta ricevuta: '.$activity, 'Ciao '.MailText::plain($row->field('first_name')).',', [
            'abbiamo confermato la tua richiesta per «'.MailText::plain($activity).'». La segreteria la esamina e ti scrive appena è approvata.',
            'Per qualsiasi dubbio scrivi alla segreteria'.$this->officeSuffix().'.',
        ]);
    }

    private function bookedMail(PublicRequest $row, Activity $a, ActivitySession $s, int $fee, int $hours, ?CarbonImmutable $deadline): void
    {
        $when = $s->session_date->format('d/m/Y').($s->start_time !== null ? ' alle '.substr($s->start_time, 0, 5) : '');
        $lines = ['il tuo posto per «'.MailText::plain($a->name).'» del '.$when.' è prenotato.'];
        if ($fee > 0 && $deadline !== null) {
            $until = $deadline->setTimezone('Europe/Rome');
            $lines[] = 'Il contributo è di '.Money::format($fee).'. Per confermare il posto versalo entro '.($hours === 1 ? '1 ora' : $hours.' ore')
                .' (cioè entro il '.$until->format('d/m/Y').' alle '.$until->format('H:i').'): per i dati del bonifico scrivi alla segreteria'.$this->officeSuffix()
                .', indicando «'.MailText::plain($a->name.' – '.$row->field('last_name')).'». Se il pagamento non arriva in tempo il posto torna libero.';
        }
        $lines[] = 'Per disdire scrivi alla segreteria'.$this->officeSuffix().'.';
        $this->mail($row->field('email'), 'Prenotazione: '.$a->name, 'Ciao '.MailText::plain($row->field('first_name')).',', $lines);
    }

    /** @param  list<string>  $lines */
    private function staffMail(string $subject, array $lines): void
    {
        $office = $this->contacts->email();
        if ($office === null) {
            return;
        }
        $app = config('app.url');
        $this->mail($office, $subject, 'Ciao,', $lines, (is_string($app) ? rtrim($app, '/') : '').'/gestionale/attivita/richieste-dal-sito');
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
     * @param  array{first_name: string, last_name: string, birth_date: string|null}  $card
     */
    private static function samePerson(array $card, PublicRequest $row): bool
    {
        return self::nameKey($card['first_name']) === self::nameKey($row->field('first_name'))
            && self::nameKey($card['last_name']) === self::nameKey($row->field('last_name'))
            && ($card['birth_date'] === null || $card['birth_date'] === substr($row->field('birth_date'), 0, 10));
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
