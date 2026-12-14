<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Services;

use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Gateways\BrevoSms;
use App\Modules\Comunicazioni\Gateways\SmsGateway;
use App\Modules\Comunicazioni\Gateways\TwilioSms;
use App\Modules\Comunicazioni\Jobs\SendBroadcastSms;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Models\CommunicationSettings;
use App\Modules\Comunicazioni\Rules\SmsRules;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Soci\Contracts\AudienceGroup;
use App\Modules\Soci\Contracts\Audiences;
use App\Modules\Soci\Contracts\ConsentChannel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;
use SensitiveParameter;

/**
 * SMS a gruppi (dal Sms del plugin). Partono solo a chi ha dato il consenso agli SMS e ha un cellulare valido; il
 * fornitore e le sue chiavi sono scelti dall'associazione (CommunicationSettings). Gli SMS contano a pezzi: si registra
 * quanti pezzi ha occupato ogni messaggio, per il consumo. Nessun prezzo qui: i prezzi sono del catalogo.
 *
 * Gli invii manuali sono fermi finché mancano i contatti della segreteria.
 *
 * @phpstan-import-type Recipient from Audiences
 */
final class SmsService
{
    /** Fornitori disponibili: id => classe. */
    private const PROVIDERS = ['brevo' => BrevoSms::class, 'twilio' => TwilioSms::class];

    /** Tetto mensile di pezzi di SMS per associazione se il catalogo non ne dà uno (decisione di Luca, 10/12/2026). */
    public const DEFAULT_MONTHLY_PARTS = 500;

    /** Da questa percentuale del tetto la pagina avvisa. */
    public const WARN_PERCENT = 80;

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly OrgContext $context,
        private readonly DatabaseManager $db,
        private readonly Audiences $audiences,
        private readonly ActivityParticipants $participants,
        private readonly OrgContacts $contacts,
        private readonly AuditLog $audit,
    ) {}

    /** @return array<string, string> id => nome dei fornitori tra cui scegliere */
    public static function providers(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $id => $class) {
            $out[$id] = (new $class([]))->label();
        }

        return $out;
    }

    /** @return array<string, string> campi di un fornitore: chiave => etichetta */
    public static function fieldsOf(string $provider): array
    {
        $class = self::PROVIDERS[$provider] ?? null;

        return $class === null ? [] : $class::fields();
    }

    /** Il fornitore configurato, o null se manca o è incompleto. */
    public function gateway(): ?SmsGateway
    {
        $s = CommunicationSettings::query()->first();
        $class = $s === null || $s->sms_provider === null ? null : (self::PROVIDERS[$s->sms_provider] ?? null);
        if ($s === null || $class === null) {
            return null;
        }
        $gateway = new $class($s->sms_config ?? []);

        return $gateway->missing() === '' ? $gateway : null;
    }

    /**
     * Salva fornitore, mittente e chiavi. Una chiave lasciata vuota resta com'era (le chiavi non tornano al browser).
     *
     * @param  array<string, string>  $keys
     */
    public function saveSettings(string $provider, string $sender, #[SensitiveParameter] array $keys): void
    {
        $class = self::PROVIDERS[$provider] ?? throw new BroadcastError('Fornitore di SMS non valido.');
        $clean = SmsRules::cleanSender($sender);
        if ($clean === '') {
            throw new BroadcastError('Il mittente va da 1 a 11 lettere o cifre, oppure è un numero.');
        }
        $s = CommunicationSettings::query()->first() ?? new CommunicationSettings;
        $config = $s->sms_provider === $provider ? ($s->sms_config ?? []) : [];
        foreach (array_keys($class::fields()) as $key) {
            $value = trim($keys[$key] ?? '');
            if ($value !== '') {
                $config[$key] = $value;
            }
        }
        $s->sms_provider = $provider;
        $s->sms_sender = $clean;
        $s->sms_config = $config;
        $s->save();
        $this->audit->record('sms.settings', 'app.communication_settings', $s->id, ['provider' => $provider]); // senza le chiavi
    }

    /** Toglie fornitore, mittente e chiavi degli SMS: da noi non resta nulla. Lo storico degli invii resta. */
    public function clearSettings(): void
    {
        $s = CommunicationSettings::query()->first();
        if ($s === null) {
            return;
        }
        $provider = $s->sms_provider;
        $s->sms_provider = null;
        $s->sms_sender = null;
        $s->sms_config = null;
        $s->save();
        $this->audit->record('sms.cleared', 'app.communication_settings', $s->id, ['provider' => $provider]); // senza le chiavi
    }

    /**
     * Chi riceverebbe l'SMS: persone del gruppo con consenso e cellulare valido, un SMS per numero.
     *
     * @return array{people: list<Recipient>, no_consent: int, no_phone: int}
     */
    public function recipients(string $audience, ?string $ref = null, ?string $date = null): array
    {
        $group = AudienceGroup::tryFrom($audience);
        if ($group !== null) {
            $rows = $this->audiences->group($group);
        } elseif ($audience === BroadcastService::ENROLLED || $audience === BroadcastService::BOOKED) {
            if ($ref === null || $ref === '') {
                throw new BroadcastError('Scegli il corso o l\'evento.');
            }
            $ids = $audience === BroadcastService::ENROLLED ? $this->participants->enrolled($ref, $date) : $this->participants->booked($ref, $date);
            $rows = $this->audiences->people($ids);
        } else {
            throw new BroadcastError('Gruppo di destinatari non valido.');
        }

        $ok = array_flip($this->audiences->withConsent(ConsentChannel::Sms, array_map(static fn (array $r): string => $r['id'], $rows)));
        $seen = [];
        $people = [];
        $noConsent = 0;
        $noPhone = 0;
        foreach ($rows as $row) {
            if (! isset($ok[$row['id']])) {
                $noConsent++;

                continue;
            }
            $phone = $row['phone'] === null ? '' : SmsRules::e164($row['phone']);
            if ($phone === '') {
                $noPhone++;

                continue;
            }
            if (isset($seen[$phone])) {
                continue;
            }
            $seen[$phone] = true;
            $people[] = $row;
        }

        return ['people' => $people, 'no_consent' => $noConsent, 'no_phone' => $noPhone];
    }

    /** Crea la comunicazione e mette in coda un SMS per destinatario. @return string id */
    public function create(string $body, string $audience, ?string $ref = null, ?string $date = null, ?string $actorId = null): string
    {
        if (! $this->contacts->complete()) {
            throw new BroadcastError('Prima di scrivere ai soci inserisci email e telefono della segreteria nei Dati dell\'ente: partono solo gli avvisi automatici.');
        }
        if ($this->gateway() === null) {
            throw new BroadcastError('Scegli il fornitore di SMS e inserisci le sue chiavi nelle impostazioni.');
        }
        $body = trim(str_replace("\r\n", "\n", $body));
        $error = SmsRules::checkText($body);
        if ($error !== null) {
            throw new BroadcastError($error);
        }
        // Gli SMS costano a ogni messaggio: come per le email, un tetto al giorno e niente doppio invio (doppio clic, pagina ricaricata).
        if (Broadcast::query()->where('channel', 'sms')->where('audience', '!=', ReminderSmsService::AUDIENCE)->where('created_at', '>=', now()->subDay())->count() >= BroadcastService::MAX_PER_DAY) {
            throw new BroadcastError('Sono già state inviate '.BroadcastService::MAX_PER_DAY.' comunicazioni SMS nelle ultime 24 ore: riprova più tardi.');
        }
        $ref = $ref !== '' ? $ref : null;
        $date = $date !== '' ? $date : null;
        $same = Broadcast::query()->where('channel', 'sms')->where('body', $body)->where('audience', $audience)->where('audience_ref', $ref)->where('audience_date', $date)
            ->where('created_at', '>=', now()->subMinutes(BroadcastService::DUPLICATE_MINUTES))->exists();
        if ($same) {
            throw new BroadcastError('Hai appena inviato questo stesso SMS a questo gruppo: controlla l\'elenco delle comunicazioni.');
        }
        $r = $this->recipients($audience, $ref, $date);
        if ($r['people'] === []) {
            throw new BroadcastError('Nessun destinatario con il consenso agli SMS e un cellulare valido in questo gruppo.');
        }
        $orgId = $this->context->require()->id;

        // Tetto di spesa: i pezzi già partiti questo mese, quelli degli SMS ancora in coda e quelli di questo invio non superano il tetto.
        $need = count($r['people']) * SmsRules::measure(SmsRules::personalize($body, 'Nomelungo', $this->orgName()))['parts'];
        $u = $this->usage();
        if ($u['cap'] < $u['used'] + $u['queued'] + $need) {
            throw new BroadcastError('Questo SMS supera il tetto di '.$u['cap'].' pezzi al mese: ne hai già usati '.$u['used'].($u['queued'] > 0 ? ' e ne hai '.$u['queued'].' in coda' : '').', questo invio ne richiede circa '.$need.'. Il conteggio riparte il primo del mese; per un tetto più alto scrivici.');
        }

        $broadcast = $this->connection()->transaction(function () use ($body, $audience, $ref, $date, $actorId, $r, $orgId): Broadcast {
            $b = Broadcast::create([
                'channel' => 'sms', 'subject' => 'SMS', 'body' => $body, 'audience' => $audience,
                'audience_ref' => $ref, 'audience_date' => $date,
                'status' => 'sending', 'total' => count($r['people']), 'no_email' => $r['no_consent'] + $r['no_phone'], 'created_by' => $actorId,
            ]);
            foreach (array_chunk($r['people'], 500) as $chunk) {
                $this->connection()->table('app.broadcast_recipients')->insert(array_map(
                    static fn (array $p): array => ['org_id' => $orgId, 'broadcast_id' => $b->id, 'person_id' => $p['id'], 'status' => 'queued'],
                    $chunk,
                ));
            }
            $this->audit->record('sms.created', 'app.broadcasts', $b->id, ['audience' => $audience, 'recipients' => count($r['people'])]); // senza il testo

            return $b;
        });
        foreach ($r['people'] as $p) {
            SendBroadcastSms::dispatch($orgId, $broadcast->id, $p['id']);
        }

        return $broadcast->id;
    }

    /**
     * Manda l'SMS a una persona (dal lavoro in coda). Il consenso si ricontrolla al momento dell'invio.
     *
     * @return int|null minuti di attesa prima di riprovare; null = finito (partito o fallito)
     */
    public function sendOne(string $broadcastId, string $personId): ?int
    {
        $broadcast = Broadcast::query()->find($broadcastId);
        $r = (array) $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->where('person_id', $personId)->first();
        if ($broadcast === null || ($r['status'] ?? null) !== 'queued') {
            return null;
        }
        $person = $this->audiences->people([$personId])[0] ?? null;
        if ($person === null || $person['anonymized'] || $this->audiences->withConsent(ConsentChannel::Sms, [$personId]) === []) {
            $this->markFailed($broadcastId, $personId, 'senza consenso agli SMS');

            return null;
        }
        $phone = $person['phone'] === null ? '' : SmsRules::e164($person['phone']);
        $gateway = $this->gateway();
        $sender = CommunicationSettings::query()->value('sms_sender');
        if ($phone === '' || $gateway === null) {
            $this->markFailed($broadcastId, $personId, $phone === '' ? 'cellulare non valido' : 'fornitore non configurato');

            return null;
        }

        $text = SmsRules::personalize($broadcast->body, $person['first_name'], $this->orgName());
        $res = $gateway->send($phone, $text, is_string($sender) ? $sender : '');
        $attempts = (is_numeric($r['attempts'] ?? null) ? (int) $r['attempts'] : 0) + 1;
        $row = $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->where('person_id', $personId);
        if ($res['ok']) {
            $row->update(['status' => 'sent', 'sent_at' => now(), 'error' => null, 'attempts' => $attempts, 'parts' => max(1, $res['parts'])]);
            $this->refresh($broadcastId);

            return null;
        }
        $wait = SmsRules::retryAfterMinutes($attempts, $res['permanent']);
        if ($wait === null) {
            $row->update(['attempts' => $attempts]);
            $this->markFailed($broadcastId, $personId, $res['error'] !== '' ? $res['error'] : 'invio non riuscito');

            return null;
        }
        $row->update(['attempts' => $attempts, 'error' => mb_substr($res['error'], 0, 240)]);

        return $wait;
    }

    public function markFailed(string $broadcastId, string $personId, string $reason = 'invio non riuscito'): void
    {
        $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)->where('person_id', $personId)->where('status', 'queued')
            ->update(['status' => 'failed', 'sent_at' => now(), 'error' => mb_substr($reason, 0, 240)]);
        $this->refresh($broadcastId);
    }

    /**
     * Le impostazioni per la pagina: mai le chiavi, solo se ci sono.
     *
     * @return array{provider: string|null, sender: string, keys: array<string, bool>, ready: bool}
     */
    public function settingsView(): array
    {
        $s = CommunicationSettings::query()->first();
        $cfg = $s->sms_config ?? [];
        $keys = [];
        foreach (self::PROVIDERS as $class) {
            foreach (array_keys($class::fields()) as $key) {
                $keys[$key] = ($cfg[$key] ?? '') !== '';
            }
        }

        return ['provider' => $s?->sms_provider, 'sender' => $s->sms_sender ?? '', 'keys' => $keys, 'ready' => $this->gateway() !== null];
    }

    /**
     * Prova di collegamento con il fornitore scelto: non manda messaggi.
     *
     * @return array{ok: bool, message: string, credits: string|null}
     */
    public function check(): array
    {
        $gateway = $this->gateway();

        return $gateway === null ? ['ok' => false, 'message' => 'Scegli il fornitore e inserisci le sue chiavi.', 'credits' => null] : $gateway->check();
    }

    /** @return int pezzi di SMS partiti dall'inizio del mese corrente: il consumo */
    public function partsThisMonth(): int
    {
        $v = $this->connection()->table('app.broadcast_recipients as r')
            ->join('app.broadcasts as b', static fn (JoinClause $j) => $j->on('b.org_id', '=', 'r.org_id')->on('b.id', '=', 'r.broadcast_id'))
            ->where('b.channel', 'sms')->where('r.status', 'sent')->where('r.sent_at', '>=', now()->startOfMonth())->sum('r.parts');

        return is_numeric($v) ? (int) $v : 0;
    }

    /** Tetto mensile di pezzi: quello del catalogo (`communications.sms_monthly`) se c'è, altrimenti 500. */
    public function monthlyCap(): int
    {
        $limit = $this->entitlements->for($this->context->require()->id)->limit(Package::Communications, 'sms_monthly');

        return is_int($limit) ? max(0, $limit) : self::DEFAULT_MONTHLY_PARTS;
    }

    /**
     * Consumo del mese rispetto al tetto: pezzi partiti, pezzi stimati degli SMS ancora in coda, tetto e avvisi.
     *
     * @return array{used: int, queued: int, cap: int, percent: int, warn: bool, full: bool}
     */
    public function usage(): array
    {
        $used = $this->partsThisMonth();
        $queued = 0;
        foreach (Broadcast::query()->where('channel', 'sms')->where('status', 'sending')->get() as $b) {
            $waiting = $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $b->id)->where('status', 'queued')->count();
            $queued += $waiting * SmsRules::measure(SmsRules::personalize($b->body, 'Nomelungo', $this->orgName()))['parts'];
        }
        $cap = $this->monthlyCap();
        $percent = $cap > 0 ? (int) min(100, floor(($used + $queued) * 100 / $cap)) : 100;

        return ['used' => $used, 'queued' => $queued, 'cap' => $cap, 'percent' => $percent, 'warn' => $percent >= self::WARN_PERCENT, 'full' => $used + $queued >= $cap];
    }

    private function refresh(string $broadcastId): void
    {
        $counts = $this->connection()->table('app.broadcast_recipients')->where('broadcast_id', $broadcastId)
            ->selectRaw("count(*) filter (where status = 'sent') as sent, count(*) filter (where status = 'failed') as failed, count(*) filter (where status = 'queued') as queued, coalesce(sum(parts), 0) as parts")->first();
        $n = (array) $counts;
        $queued = is_numeric($n['queued'] ?? null) ? (int) $n['queued'] : 0;
        Broadcast::query()->whereKey($broadcastId)->update([
            'sent' => is_numeric($n['sent'] ?? null) ? (int) $n['sent'] : 0,
            'failed' => is_numeric($n['failed'] ?? null) ? (int) $n['failed'] : 0,
            'parts' => is_numeric($n['parts'] ?? null) ? (int) $n['parts'] : 0,
            'status' => $queued > 0 ? 'sending' : 'done',
            'finished_at' => $queued > 0 ? null : now(),
        ]);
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
