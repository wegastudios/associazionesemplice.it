<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Services;

use App\Modules\AreaSoci\Contracts\MemberNotifications;
use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Jobs\SendBroadcastEmail;
use App\Modules\Comunicazioni\Mail\BroadcastMail;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Core\Contracts\FiscalYearCalendar;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\AudienceGroup;
use App\Modules\Soci\Contracts\Audiences;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Mail;

/**
 * Comunicazioni a gruppi (dal Broadcasts del plugin): un messaggio email a un gruppo di persone, una email per persona
 * (nessun indirizzo visibile agli altri). Ogni destinatario è un lavoro in coda sulla posta massiva (tetti orari, nuovi
 * tentativi, attese del server di posta: li gestisce MailQueue). Nel database restano solo gli identificativi: indirizzo
 * e nome si ricavano al momento dell'invio.
 *
 * Gli invii manuali sono fermi finché mancano i contatti della segreteria (OrgContacts): partono solo quelli automatici.
 *
 * @phpstan-import-type Recipient from Audiences
 */
final class BroadcastService
{
    public const MAX_SUBJECT = 120;

    public const MAX_BODY = 5000;

    public const MAX_PER_DAY = 20;

    /** Minuti in cui lo stesso messaggio allo stesso gruppo non si rimanda (doppio clic, pagina ricaricata). */
    public const DUPLICATE_MINUTES = 10;

    /**
     * Mesi di conservazione di oggetto, testo e destinatari dalla chiusura dell'anno fiscale dell'invio: regola fissa, non
     * un'impostazione (titolare 10/12/2026). Nel plugin i destinatari restano 24 mesi.
     */
    public const KEEP_MONTHS = 12;

    /** Se l'anno dell'invio non è chiuso, mesi dall'invio. */
    public const UNCLOSED_MONTHS = 24;

    /** Al posto del testo cancellato: le colonne non possono essere vuote. */
    public const TEXT_REMOVED = 'Testo cancellato per fine conservazione';

    private const CHUNK = 500;

    /** Gruppi legati a un'attività: iscritti a un corso, prenotati a un evento (a una data, se data). */
    public const ENROLLED = 'enrolled';

    public const BOOKED = 'booked';

    public function __construct(
        private readonly OrgContext $context,
        private readonly DatabaseManager $db,
        private readonly Audiences $audiences,
        private readonly ActivityParticipants $participants,
        private readonly OrgContacts $contacts,
        private readonly AuditLog $audit,
        private readonly FiscalYearCalendar $calendar,
        private readonly MemberNotifications $push,
    ) {}

    /**
     * Gruppi tra cui scegliere: chiave => etichetta.
     *
     * @return array<string, string>
     */
    public static function audienceLabels(): array
    {
        return [
            AudienceGroup::Active->value => 'Soci con la tessera in regola',
            AudienceGroup::All->value => 'Tutte le persone in anagrafica',
            AudienceGroup::Expiring->value => 'Soci con la tessera in scadenza',
            AudienceGroup::Expired->value => 'Soci con la tessera scaduta',
            AudienceGroup::Volunteers->value => 'Soci e volontari',
            AudienceGroup::Guests->value => 'Ospiti',
            AudienceGroup::WithoutRules->value => 'Persone che non hanno accettato il regolamento',
            self::ENROLLED => 'Iscritti a un corso',
            self::BOOKED => 'Prenotati a un evento o a una lezione',
        ];
    }

    /**
     * Gruppi per le email a gruppi: sono solo avvisi di servizio (corsi, eventi, tessere), quindi senza «Tutte le persone
     * in anagrafica», che arriverebbe anche a chi non ha dato il consenso. Il resto passa dalla newsletter con consenso.
     *
     * @return array<string, string>
     */
    public static function emailAudiences(): array
    {
        return array_diff_key(self::audienceLabels(), [AudienceGroup::All->value => true]);
    }

    /**
     * Le persone di un gruppo con un indirizzo email (la propria o, per un ospite, quello di chi lo ospita), senza
     * doppioni di indirizzo.
     *
     * @return array{people: list<Recipient>, no_email: int}
     */
    public function recipients(string $audience, ?string $ref = null, ?string $date = null): array
    {
        $group = AudienceGroup::tryFrom($audience);
        if ($group !== null) {
            $rows = $this->audiences->group($group);
        } elseif ($audience === self::ENROLLED || $audience === self::BOOKED) {
            if ($ref === null || $ref === '') {
                throw new BroadcastError('Scegli il corso o l\'evento.');
            }
            $ids = $audience === self::ENROLLED ? $this->participants->enrolled($ref, $date) : $this->participants->booked($ref, $date);
            $rows = $this->audiences->people($ids);
        } else {
            throw new BroadcastError('Gruppo di destinatari non valido.');
        }

        $seen = [];
        $people = [];
        $noEmail = 0;
        foreach ($rows as $row) {
            $email = $row['email'] === null ? '' : mb_strtolower(trim($row['email']));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $noEmail++;

                continue;
            }
            if (isset($seen[$email])) {
                continue;
            }
            $seen[$email] = true;
            $people[] = $row;
        }

        return ['people' => $people, 'no_email' => $noEmail];
    }

    /** Senza i contatti della segreteria non parte nessun invio manuale. */
    public function assertCanSendManually(): void
    {
        if (! $this->contacts->complete()) {
            throw new BroadcastError('Prima di scrivere ai soci inserisci email e telefono della segreteria nei Dati dell\'ente: partono solo gli avvisi automatici.');
        }
    }

    /** Crea la comunicazione e mette in coda una email per destinatario. @return string id della comunicazione */
    public function create(string $subject, string $body, string $audience, ?string $ref = null, ?string $date = null, ?string $actorId = null): string
    {
        $this->assertCanSendManually();
        $subject = trim((string) preg_replace('/\s+/', ' ', $subject)); // una sola riga: niente a capo nell'oggetto
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($subject === '' || $body === '') {
            throw new BroadcastError('Scrivi l\'oggetto e il testo del messaggio.');
        }
        if (mb_strlen($subject) > self::MAX_SUBJECT || mb_strlen($body) > self::MAX_BODY) {
            throw new BroadcastError('Messaggio troppo lungo: oggetto fino a '.self::MAX_SUBJECT.' caratteri, testo fino a '.self::MAX_BODY.'.');
        }
        $last24h = Broadcast::query()->where('channel', 'email')->where('created_at', '>=', now()->subDay())->count();
        if ($last24h >= self::MAX_PER_DAY) {
            throw new BroadcastError('Sono già state inviate '.self::MAX_PER_DAY.' comunicazioni nelle ultime 24 ore: riprova più tardi.');
        }

        // Un doppio clic o un secondo invio dallo stesso modulo non rimanda lo stesso messaggio allo stesso gruppo.
        $ref = $ref !== '' ? $ref : null;
        $date = $date !== '' ? $date : null;
        $same = Broadcast::query()->where('channel', 'email')->where('subject', $subject)->where('body', $body)->where('audience', $audience)
            ->where('audience_ref', $ref)->where('audience_date', $date)->where('created_at', '>=', now()->subMinutes(self::DUPLICATE_MINUTES))->exists();
        if ($same) {
            throw new BroadcastError('Hai appena inviato questo stesso messaggio a questo gruppo: controlla l\'elenco delle comunicazioni.');
        }

        $r = $this->recipients($audience, $ref, $date);
        if ($r['people'] === []) {
            throw new BroadcastError('Nessun destinatario con un indirizzo email in questo gruppo.');
        }
        $orgId = $this->context->require()->id;

        $broadcast = $this->connection()->transaction(function () use ($subject, $body, $audience, $ref, $date, $actorId, $r, $orgId): Broadcast {
            $b = Broadcast::create([
                'subject' => $subject, 'body' => $body, 'audience' => $audience, 'audience_ref' => $ref, 'audience_date' => $date,
                'status' => 'sending', 'total' => count($r['people']), 'no_email' => $r['no_email'], 'created_by' => $actorId,
            ]);
            foreach (array_chunk($r['people'], self::CHUNK) as $chunk) {
                $this->connection()->table('app.broadcast_recipients')->insert(array_map(
                    static fn (array $p): array => ['org_id' => $orgId, 'broadcast_id' => $b->id, 'person_id' => $p['id'], 'status' => 'queued'],
                    $chunk,
                ));
            }
            $this->audit->record('broadcast.created', 'app.broadcasts', $b->id, ['audience' => $audience, 'recipients' => count($r['people'])]); // senza il testo

            return $b;
        });

        foreach ($r['people'] as $p) {
            SendBroadcastEmail::dispatch($orgId, $broadcast->id, $p['id']);
        }

        return $broadcast->id;
    }

    /** Manda la email a una persona (dal lavoro in coda). Un errore di posta si rilancia: la coda riprova. */
    public function sendOne(string $broadcastId, string $personId): void
    {
        $broadcast = Broadcast::query()->find($broadcastId);
        $status = $this->recipientStatus($broadcastId, $personId);
        if ($broadcast === null || $status !== 'queued') {
            return; // già mandata (un secondo lavoro per la stessa persona non manda due volte) o cancellata
        }
        $person = $this->audiences->people([$personId])[0] ?? null;
        $email = $person === null ? null : $person['email'];
        if ($person === null || $email === null || $email === '' || $person['anonymized']) {
            $this->markFailed($broadcastId, $personId, 'senza indirizzo email');

            return;
        }

        Mail::to($email)->send($this->mail($broadcast->subject, $this->personalize($broadcast->body, $person['first_name'])));
        $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->where('person_id', $personId)
            ->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
        rescue(fn (): int => $this->push->notify([$personId], $broadcast->subject, $this->personalize($broadcast->body, $person['first_name']), '/area'));
        $this->refresh($broadcastId);
    }

    /** La email non è partita nemmeno dopo i nuovi tentativi della coda. */
    public function markFailed(string $broadcastId, string $personId, string $reason = 'invio non riuscito'): void
    {
        $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->where('person_id', $personId)->where('status', 'queued')
            ->update(['status' => 'failed', 'sent_at' => now(), 'error' => mb_substr($reason, 0, 240)]);
        $this->refresh($broadcastId);
    }

    /** Una prova al solo indirizzo indicato (non viene registrata). */
    public function sendTest(string $subject, string $body, string $to, string $firstName = ''): void
    {
        $this->assertCanSendManually();
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new BroadcastError('Il tuo utente non ha un indirizzo email valido.');
        }
        $subject = trim((string) preg_replace('/\s+/', ' ', $subject));
        if ($subject === '' || trim($body) === '') {
            throw new BroadcastError('Scrivi l\'oggetto e il testo del messaggio.');
        }
        Mail::to($to)->send($this->mail('[Prova] '.$subject, $this->personalize(trim($body), $firstName)));
    }

    /** Rimette in coda le email non partite. @return int rimesse in coda */
    public function retryFailed(string $broadcastId): int
    {
        $this->assertCanSendManually();
        $ids = $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->where('status', 'failed')->pluck('person_id')->all();
        if ($ids === []) {
            return 0;
        }
        $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->where('status', 'failed')->update(['status' => 'queued', 'error' => null, 'sent_at' => null]);
        Broadcast::query()->whereKey($broadcastId)->update(['status' => 'sending', 'finished_at' => null]);
        $orgId = $this->context->require()->id;
        foreach ($ids as $id) {
            if (is_string($id)) {
                SendBroadcastEmail::dispatch($orgId, $broadcastId, $id);
            }
        }
        $this->refresh($broadcastId);

        return count($ids);
    }

    /**
     * Lavoro giornaliero: cancella i destinatari delle comunicazioni scadute ({@see expiry()}). Le comunicazioni restano
     * con i loro totali. Non tocca quelle in corso.
     *
     * @return int destinatari cancellati
     */
    public function purgeRecipients(): int
    {
        $n = 0;
        foreach (array_chunk($this->expired(), self::CHUNK) as $ids) {
            $n += $this->connection()->table('app.broadcast_recipients')->whereIn('broadcast_id', $ids)->delete();
        }

        return $n;
    }

    /**
     * Lavoro giornaliero: cancella oggetto e testo delle comunicazioni (email e SMS) scadute ({@see expiry()}). Restano
     * gruppo, date e totali. Non tocca quelle in corso.
     *
     * @return int comunicazioni a cui si è tolto il testo
     */
    public function purgeTexts(): int
    {
        $n = 0;
        foreach (array_chunk($this->expired(), self::CHUNK) as $ids) {
            $n += Broadcast::query()->whereKey($ids)->where('body', '<>', self::TEXT_REMOVED)->update(['subject' => self::TEXT_REMOVED, 'body' => self::TEXT_REMOVED]);
        }

        return $n;
    }

    /**
     * Fino a quando si tengono testo e destinatari di una comunicazione inviata il giorno $sent. Anno fiscale dell'invio
     * chiuso: 12 mesi dalla più tarda tra fine anno e chiusura, come i documenti. Anno aperto o che non c'è: 24 mesi dall'invio.
     *
     * @param  list<array{starts: CarbonImmutable, ends: CarbonImmutable, closed: ?CarbonImmutable}>  $years
     */
    public static function expiry(CarbonImmutable $sent, array $years): CarbonImmutable
    {
        $day = $sent->toDateString();
        foreach ($years as $y) {
            if ($y['closed'] !== null && $day >= $y['starts']->toDateString() && $day <= $y['ends']->toDateString()) {
                $from = max($y['ends']->toDateString(), $y['closed']->toDateString());

                return CarbonImmutable::parse($from)->addMonthsNoOverflow(self::KEEP_MONTHS);
            }
        }

        return CarbonImmutable::parse($day)->addMonthsNoOverflow(self::UNCLOSED_MONTHS);
    }

    /** @return list<string> le comunicazioni finite di cui testo e destinatari sono scaduti */
    private function expired(): array
    {
        $today = CarbonImmutable::now('Europe/Rome')->toDateString();
        $years = null;
        $out = [];
        // Nessuna scade prima di 12 mesi dall'invio: le più recenti non si leggono nemmeno.
        $rows = Broadcast::query()->where('status', 'done')->whereRaw('COALESCE(finished_at, created_at) < ?', [now()->subMonths(self::KEEP_MONTHS)])
            ->toBase()->selectRaw('id, COALESCE(finished_at, created_at) AS sent')->get();
        foreach ($rows as $row) {
            $id = $row->id ?? null;
            $sent = $row->sent ?? null;
            if (! is_string($id) || ! is_string($sent)) {
                continue;
            }
            $years ??= $this->calendar->years();
            if (self::expiry(CarbonImmutable::parse($sent)->setTimezone('Europe/Rome'), $years)->toDateString() < $today) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * L'elenco di chi ha ricevuto una comunicazione, con i nomi di oggi (finché la persona esiste e non è anonimizzata).
     *
     * @return list<array{person_id: string, name: string, status: string, error: string|null}>
     */
    public function recipientsOf(string $broadcastId): array
    {
        $rows = $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->orderBy('person_id')->get(['person_id', 'status', 'error']);
        $ids = [];
        foreach ($rows as $r) {
            $ids[] = is_string($r->person_id ?? null) ? $r->person_id : '';
        }
        $names = [];
        foreach ($this->audiences->people($ids) as $p) {
            $names[$p['id']] = trim($p['first_name'].' '.$p['last_name']);
        }

        $out = [];
        foreach ($rows as $r) {
            $id = is_string($r->person_id ?? null) ? $r->person_id : '';
            $out[] = [
                'person_id' => $id,
                'name' => $names[$id] ?? '—',
                'status' => is_string($r->status ?? null) ? $r->status : '',
                'error' => is_string($r->error ?? null) ? $r->error : null,
            ];
        }

        return $out;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Broadcast> */
    public function recent(int $limit = 30): \Illuminate\Database\Eloquent\Collection
    {
        return Broadcast::query()->where('channel', 'email')->orderByDesc('created_at')->limit($limit)->get();
    }

    private function refresh(string $broadcastId): void
    {
        $counts = $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)
            ->selectRaw("count(*) filter (where status = 'sent') as sent, count(*) filter (where status = 'failed') as failed, count(*) filter (where status = 'queued') as queued")->first();
        $n = (array) $counts;
        $queued = is_numeric($n['queued'] ?? null) ? (int) $n['queued'] : 0;
        Broadcast::query()->whereKey($broadcastId)->update([
            'sent' => is_numeric($n['sent'] ?? null) ? (int) $n['sent'] : 0,
            'failed' => is_numeric($n['failed'] ?? null) ? (int) $n['failed'] : 0,
            'status' => $queued > 0 ? 'sending' : 'done',
            'finished_at' => $queued > 0 ? null : now(),
        ]);
    }

    private function recipientStatus(string $broadcastId, string $personId): ?string
    {
        $status = $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->where('person_id', $personId)->value('status');

        return is_string($status) ? $status : null;
    }

    private function personalize(string $body, string $firstName): string
    {
        return strtr($body, ['{nome}' => $firstName, '{associazione}' => $this->orgName()]);
    }

    private function mail(string $subject, string $text): BroadcastMail
    {
        $c = $this->contacts->all();

        return new BroadcastMail($this->orgName(), $subject, $text, $c === null ? '' : OrgContacts::line($c['email'], $c['phone']), $c['email'] ?? null);
    }

    private function orgName(): string
    {
        $name = $this->connection()->table('app.orgs')->value('name');

        return is_string($name) ? $name : '';
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
