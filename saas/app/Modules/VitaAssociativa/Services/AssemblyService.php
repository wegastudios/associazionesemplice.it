<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\MailText;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\QueuedMail;
use App\Modules\Soci\Contracts\People;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\VitaAssociativa\Models\Assembly;
use App\Modules\VitaAssociativa\Models\AssemblyAttendee;
use App\Modules\VitaAssociativa\Models\AssemblyProxy;
use App\Modules\VitaAssociativa\Models\AssemblyProxyRequest;
use App\Modules\VitaAssociativa\Models\Minute;
use App\Modules\VitaAssociativa\Rules\AssemblyRules;
use App\Modules\VitaAssociativa\Rules\PollRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Throwable;

/**
 * Assemblee dei soci (dal plugin, Assemblies): registro, convocazione per email, presenze, deleghe tra soci, numero
 * legale, chiusura e verbale collegato. Ha diritto di intervenire chi ha diritto di voto (Soci\Contracts\VotingMembers,
 * la stessa regola del conteggio per il RUNTS). Le regole pure stanno in Rules\AssemblyRules.
 *
 * Il chiuso è chiuso: un'assemblea con la prima convocazione in un esercizio chiuso non si crea, non si modifica, non si
 * convoca, non cambia presenze né deleghe e non si cancella, anche se non è stata svolta (può esserci un libro fisico).
 *
 * @phpstan-type Tally array{eligible: int, present: int, proxies: int, quorum: array{counted: int, required: int, reached: bool}, call: int, percent: int}
 * @phpstan-type AssemblyRow array{id: string, kind: string, kind_label: string, title: string, first_call_at: string, second_call_at: string, place: string, agenda: string, quorum_first: int, quorum_second: int, status: string, status_label: string, convened_on: string|null, call_held: int, eligible_at_close: int|null, minutes_id: string|null}
 */
final readonly class AssemblyService
{
    public const MAX_AGENDA = 5000;

    /** Tipo del registro dei promemoria (app.reminders): un avviso di convocazione per persona e assemblea. */
    public const NOTICE_KIND = 'assembly_call';

    public function __construct(
        private OrgContext $context,
        private DatabaseManager $db,
        private YearLock $lock,
        private AuditLog $audit,
        private VotingMembers $voters,
        private MinuteService $minutes,
        private People $people,
        private OrgContacts $contacts,
        private AreaLink $area,
    ) {}

    // ---------- Registro ----------

    /**
     * @param  array<string, mixed>  $in
     *
     * @throws InvalidArgumentException
     */
    public function save(?string $id, array $in, ?string $userId = null): Assembly
    {
        $old = $id !== null ? $this->find($id) : null;
        if ($old !== null) {
            $this->assertOpen($old); // prima di ogni altro controllo: in un anno chiuso il messaggio è sempre lo stesso
            if ($old->status === AssemblyRules::HELD) {
                throw new InvalidArgumentException('L\'assemblea è già stata svolta: non si modifica più.');
            }
        }
        $title = mb_substr(self::text($in, 'title'), 0, 190);
        if ($title === '') {
            throw new InvalidArgumentException('Scrivi il titolo.');
        }
        $kind = self::text($in, 'kind');
        $kind = isset(AssemblyRules::kinds()[$kind]) ? $kind : AssemblyRules::ORDINARY;
        $first = PollRules::parseLocal(self::text($in, 'first_call_at'));
        $second = PollRules::parseLocal(self::text($in, 'second_call_at'));
        if ($first === null) {
            throw new InvalidArgumentException('Indica data e ora della prima convocazione.');
        }
        $this->lock->assertOpen(substr($first, 0, 10)); // nemmeno si sposta o si crea in un anno chiuso
        $err = AssemblyRules::checkCalls($first, $second ?? '');
        if ($err !== null) {
            throw new InvalidArgumentException($err);
        }
        $defaults = AssemblyRules::defaultQuorum($kind);
        $d = [
            'kind' => $kind, 'title' => $title, 'first_call_at' => self::at($first), 'second_call_at' => $second === null ? null : self::at($second),
            'place' => mb_substr(self::text($in, 'place'), 0, 190), 'agenda' => mb_substr(self::text($in, 'agenda'), 0, self::MAX_AGENDA),
            'quorum_first' => self::percent($in, 'quorum_first', $defaults[0]), 'quorum_second' => self::percent($in, 'quorum_second', $defaults[1]),
        ];
        if ($old !== null) {
            $old->update($d);
            $this->audit->record('assembly.updated', 'app.assemblies', $old->id, ['kind' => $kind]);

            return $old;
        }
        $a = Assembly::query()->create($d + ['status' => AssemblyRules::DRAFT, 'created_by' => $userId]);
        $this->audit->record('assembly.created', 'app.assemblies', $a->id, ['kind' => $kind]);

        return $a;
    }

    /** @throws InvalidArgumentException */
    public function delete(string $id): void
    {
        $a = $this->need($id);
        $this->assertOpen($a);
        if ($a->status === AssemblyRules::HELD) {
            throw new InvalidArgumentException('Un\'assemblea svolta resta nel registro: si può solo consultare.');
        }
        $a->update(['deleted_at' => now()]);
        $this->audit->record('assembly.deleted', 'app.assemblies', $a->id);
    }

    public function find(string $id): ?Assembly
    {
        return Assembly::query()->whereNull('deleted_at')->find($id);
    }

    /** @return list<AssemblyRow> dalla più recente */
    public function all(): array
    {
        return array_values(Assembly::query()->whereNull('deleted_at')->orderByDesc('first_call_at')->orderByDesc('id')->get()
            ->map(static fn (Assembly $a): array => self::row($a))->all());
    }

    /** @return AssemblyRow */
    public static function row(Assembly $a): array
    {
        return [
            'id' => $a->id, 'kind' => $a->kind, 'kind_label' => AssemblyRules::kinds()[$a->kind] ?? $a->kind, 'title' => $a->title,
            'first_call_at' => PollRules::toLocal($a->first_call_at->setTimezone('Europe/Rome')->format('Y-m-d H:i:s')),
            'second_call_at' => $a->second_call_at === null ? '' : PollRules::toLocal($a->second_call_at->setTimezone('Europe/Rome')->format('Y-m-d H:i:s')),
            'place' => (string) $a->place, 'agenda' => (string) $a->agenda, 'quorum_first' => $a->quorum_first, 'quorum_second' => $a->quorum_second,
            'status' => $a->status, 'status_label' => AssemblyRules::statusLabels()[$a->status] ?? $a->status,
            'convened_on' => $a->convened_on?->format('Y-m-d'), 'call_held' => $a->call_held, 'eligible_at_close' => $a->eligible_at_close,
            'minutes_id' => $a->minutes_id,
        ];
    }

    // ---------- Chi ha diritto di intervenire ----------

    /** @return list<string> */
    public function eligibleIds(): array
    {
        return $this->voters->ids($this->today());
    }

    /** @return list<array{id: string, name: string}> i soci con diritto di intervenire oggi, per cognome */
    public function eligiblePeople(): array
    {
        return $this->named($this->eligibleIds());
    }

    public function isEligible(string $personId): bool
    {
        return $this->voters->isVoter($personId, $this->today());
    }

    // ---------- Convocazione ----------

    /**
     * Convoca l'assemblea: lo stato diventa «Convocata» e ogni socio con diritto riceve l'avviso per email (una sola
     * volta per persona). Richiamandola su un'assemblea già convocata si mandano gli avvisi a chi non li ha ricevuti.
     * Il preavviso breve è un avviso, mai un blocco.
     *
     * @return array{sent: int, no_email: int, warning: string}
     *
     * @throws InvalidArgumentException
     */
    public function convene(string $id, bool $send = true): array
    {
        $a = $this->need($id);
        $this->assertOpen($a);
        if ($a->status !== AssemblyRules::CONVENED && ! AssemblyRules::canMove($a->status, AssemblyRules::CONVENED)) {
            throw new InvalidArgumentException('Questa assemblea non si può convocare (stato: '.(AssemblyRules::statusLabels()[$a->status] ?? $a->status).').');
        }
        if (trim((string) $a->agenda) === '') {
            throw new InvalidArgumentException('Scrivi l\'ordine del giorno prima di convocare.');
        }
        if ($a->status !== AssemblyRules::CONVENED) {
            $a->update(['status' => AssemblyRules::CONVENED, 'convened_on' => $this->today()]);
            $this->audit->record('assembly.convened', 'app.assemblies', $a->id);
        }
        $warning = AssemblyRules::noticeWarning(AssemblyRules::noticeDays($this->day($a->convened_on?->format('Y-m-d')), $a->first_call_at->setTimezone('Europe/Rome')->format('Y-m-d')));
        $sent = 0;
        $none = 0;
        if ($send) {
            foreach ($this->eligibleIds() as $personId) {
                $result = $this->notify($a, $personId);
                $sent += $result === 1 ? 1 : 0;
                $none += $result === -1 ? 1 : 0;
            }
            $this->audit->record('assembly.announced', 'app.assemblies', $a->id, ['sent' => $sent]);
        }

        return ['sent' => $sent, 'no_email' => $none, 'warning' => $warning];
    }

    /** Cambia stato: annullata, tornata in bozza. @throws InvalidArgumentException */
    public function move(string $id, string $to): void
    {
        $a = $this->need($id);
        $this->assertOpen($a);
        if (! AssemblyRules::canMove($a->status, $to)) {
            throw new InvalidArgumentException('Questa operazione non è possibile per lo stato attuale dell\'assemblea.');
        }
        $a->update(['status' => $to]);
        $this->audit->record('assembly.'.$to, 'app.assemblies', $a->id);
    }

    // ---------- Presenze ----------

    /** @return list<string> gli id delle persone presenti */
    public function presentIds(string $id): array
    {
        return $this->strings(AssemblyAttendee::query()->where('assembly_id', $id)->pluck('person_id')->all());
    }

    /**
     * Registra chi è presente (sostituisce l'elenco). Si registrano solo i soci con diritto di intervenire.
     *
     * @param  list<string>  $personIds
     *
     * @throws InvalidArgumentException
     */
    public function setAttendance(string $id, array $personIds): int
    {
        $a = $this->need($id);
        $this->assertOpen($a);
        if ($a->status === AssemblyRules::HELD || $a->status === AssemblyRules::CANCELLED) {
            throw new InvalidArgumentException('Le presenze si registrano finché l\'assemblea non è svolta o annullata.');
        }
        $ok = array_flip($this->eligibleIds());
        $ids = array_values(array_filter(array_unique($personIds), static fn (string $p): bool => isset($ok[$p])));

        return $this->connection()->transaction(function () use ($a, $ids): int {
            AssemblyAttendee::query()->where('assembly_id', $a->id)->delete();
            foreach ($ids as $pid) {
                AssemblyAttendee::query()->create(['assembly_id' => $a->id, 'person_id' => $pid, 'marked_at' => now()]);
            }
            $this->audit->record('assembly.attendance', 'app.assemblies', $a->id, ['present' => count($ids)]);

            return count($ids);
        });
    }

    /** @return list<array{id: string, name: string}> i presenti, per cognome */
    public function presentPeople(string $id): array
    {
        return $this->named($this->presentIds($id));
    }

    // ---------- Deleghe ----------

    /** @return list<array{delegator_id: string, delegate_id: string, delegator: string, delegate: string}> */
    public function proxies(string $id): array
    {
        $rows = AssemblyProxy::query()->where('assembly_id', $id)->get();
        $names = $this->names($this->strings($rows->pluck('delegator_id')->merge($rows->pluck('delegate_id'))->unique()->values()->all()));
        $out = [];
        foreach ($rows as $x) {
            $out[] = [
                'delegator_id' => $x->delegator_id, 'delegate_id' => $x->delegate_id,
                'delegator' => $names[$x->delegator_id] ?? 'Persona anonimizzata', 'delegate' => $names[$x->delegate_id] ?? 'Persona anonimizzata',
            ];
        }
        usort($out, static fn (array $p, array $q): int => [$p['delegate'], $p['delegator']] <=> [$q['delegate'], $q['delegator']]);

        return $out;
    }

    /**
     * Registra una delega. Vale per una sola assemblea, tra soci in regola, senza catene (chi riceve non delega e chi
     * delega non riceve), fino al massimo di legge per delegato.
     *
     * @param  bool  $staff  true: la segreteria registra una delega scritta anche su un'assemblea in bozza; false: il socio, solo su un'assemblea convocata
     *
     * @throws InvalidArgumentException
     */
    public function addProxy(string $id, string $delegator, string $delegate, bool $staff = true, ?string $userId = null): void
    {
        $this->connection()->transaction(function () use ($id, $delegator, $delegate, $staff, $userId): void {
            // Una delega alla volta per assemblea: i controlli sul massimo non si superano con due richieste insieme.
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['assembly:'.$id]);
            $a = $this->need($id);
            $this->assertOpen($a);
            if (! in_array($a->status, $staff ? [AssemblyRules::DRAFT, AssemblyRules::CONVENED] : [AssemblyRules::CONVENED], true)) {
                throw new InvalidArgumentException('Le deleghe si danno prima dell\'assemblea, quando è stata convocata.');
            }
            if (! $this->exists($delegator) || ! $this->exists($delegate)) {
                throw new InvalidArgumentException('Socio non trovato.');
            }
            $eligible = $this->eligibleIds();
            $all = AssemblyProxy::query()->where('assembly_id', $id)->get();
            $reason = AssemblyRules::proxyRefusal(
                $delegator, $delegate, in_array($delegator, $eligible, true), in_array($delegate, $eligible, true),
                $this->strings($all->where('delegate_id', $delegate)->pluck('delegator_id')->values()->all()),
                $this->strings($all->pluck('delegator_id')->all()), $this->strings($all->pluck('delegate_id')->all()),
                AssemblyRules::maxProxies(count($eligible)), ! $staff,
            );
            if ($reason !== '') {
                throw new InvalidArgumentException($reason);
            }
            AssemblyProxy::query()->create(['assembly_id' => $id, 'delegator_id' => $delegator, 'delegate_id' => $delegate, 'created_by' => $userId]);
            AssemblyProxyRequest::query()->where('assembly_id', $id)->where('delegator_id', $delegator)->delete(); // la delega vera sostituisce quella da verificare
            $this->audit->record('assembly.proxy_added', 'app.assemblies', $id, ['delegator' => $delegator, 'delegate' => $delegate]);
        });
    }

    /**
     * Deleghe scritte dal socio con un nome non riconosciuto, da verificare dalla segreteria.
     *
     * @return list<array{delegator_id: string, delegate_id: string, delegator: string, delegate: string}> delegate_id è vuoto; delegate è il testo digitato
     */
    public function pendingProxies(string $id): array
    {
        $rows = AssemblyProxyRequest::query()->where('assembly_id', $id)->get();
        $names = $this->names($this->strings($rows->pluck('delegator_id')->unique()->values()->all()));
        $out = [];
        foreach ($rows as $x) {
            $out[] = ['delegator_id' => $x->delegator_id, 'delegate_id' => '', 'delegator' => $names[$x->delegator_id] ?? 'Persona anonimizzata', 'delegate' => $x->delegate_text];
        }

        return $out;
    }

    /** Il testo digitato dal socio, se la segreteria deve ancora verificarlo. */
    public function pendingText(string $id, string $delegator): ?string
    {
        $t = AssemblyProxyRequest::query()->where('assembly_id', $id)->where('delegator_id', $delegator)->value('delegate_text');

        return is_string($t) ? $t : null;
    }

    /**
     * Registra una delega scritta da verificare (nome digitato non riconosciuto). Solo su un'assemblea convocata e per un
     * socio con diritto di voto; una sola per socio e assemblea.
     *
     * @throws InvalidArgumentException
     */
    public function requestProxy(string $id, string $delegator, string $text): void
    {
        $this->connection()->transaction(function () use ($id, $delegator, $text): void {
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['assembly:'.$id]);
            $a = $this->need($id);
            $this->assertOpen($a);
            if ($a->status !== AssemblyRules::CONVENED) {
                throw new InvalidArgumentException('Le deleghe si danno prima dell\'assemblea, quando è stata convocata.');
            }
            if (! $this->isEligible($delegator)) {
                throw new InvalidArgumentException('Solo i soci con diritto di voto possono delegare.');
            }
            $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 120);
            if ($text === '') {
                throw new InvalidArgumentException('Scrivi il nome di chi vuoi delegare.');
            }
            if (AssemblyProxy::query()->where('assembly_id', $id)->where('delegator_id', $delegator)->exists()) {
                throw new InvalidArgumentException('Hai già dato una delega per questa assemblea: revocala prima.');
            }
            AssemblyProxyRequest::query()->where('assembly_id', $id)->where('delegator_id', $delegator)->delete();
            AssemblyProxyRequest::query()->create(['assembly_id' => $id, 'delegator_id' => $delegator, 'delegate_text' => $text]);
            $this->audit->record('assembly.proxy_requested', 'app.assemblies', $id, ['delegator' => $delegator]);
        });
    }

    /** @throws InvalidArgumentException */
    public function revokeProxy(string $id, string $delegator): void
    {
        $a = $this->need($id);
        $this->assertOpen($a);
        if (! in_array($a->status, [AssemblyRules::DRAFT, AssemblyRules::CONVENED], true)) {
            throw new InvalidArgumentException('Le deleghe si revocano prima dell\'assemblea.');
        }
        AssemblyProxy::query()->where('assembly_id', $id)->where('delegator_id', $delegator)->delete();
        AssemblyProxyRequest::query()->where('assembly_id', $id)->where('delegator_id', $delegator)->delete();
        $this->audit->record('assembly.proxy_revoked', 'app.assemblies', $id, ['delegator' => $delegator]);
    }

    // ---------- Numero legale ----------

    /**
     * Le deleghe che contano: il delegato è presente, chi ha delegato non è venuto di persona e (finché l'assemblea non è
     * svolta) è ancora un socio in regola.
     *
     * @param  list<string>  $present
     * @return list<array{delegator_id: string, delegate_id: string, delegator: string, delegate: string}>
     */
    public function countedProxies(Assembly $a, array $present): array
    {
        $live = $a->status !== AssemblyRules::HELD;
        $ok = $live ? array_flip($this->eligibleIds()) : [];
        $here = array_flip($present);
        $out = [];
        foreach ($this->proxies($a->id) as $x) {
            if (isset($here[$x['delegate_id']]) && ! isset($here[$x['delegator_id']]) && (! $live || isset($ok[$x['delegator_id']]))) {
                $out[] = $x;
            }
        }

        return $out;
    }

    /**
     * Situazione delle presenze. Le deleghe contano solo se chi le ha ricevute è presente e chi ha delegato non è venuto
     * di persona.
     *
     * @param  int  $call  1 = prima convocazione, 2 = seconda (0 = quella già scelta, altrimenti la prima)
     * @return Tally
     *
     * @throws InvalidArgumentException
     */
    public function tally(string $id, int $call = 0): array
    {
        $a = $this->need($id);
        $present = $this->presentIds($id);
        $proxies = count($this->countedProxies($a, $present));
        $eligible = $a->status === AssemblyRules::HELD && $a->eligible_at_close !== null ? $a->eligible_at_close : count($this->eligibleIds());
        $call = $call !== 0 ? $call : ($a->call_held !== 0 ? $a->call_held : 1);
        $percent = AssemblyRules::percentForCall($call, $a->quorum_first, $a->quorum_second);

        return [
            'eligible' => $eligible, 'present' => count($present), 'proxies' => $proxies,
            'quorum' => AssemblyRules::quorum($eligible, count($present), $proxies, $percent), 'call' => $call, 'percent' => $percent,
        ];
    }

    /**
     * Chiude l'assemblea come «Svolta» nella convocazione indicata e fotografa il numero degli aventi diritto.
     *
     * @return Tally
     *
     * @throws InvalidArgumentException
     */
    public function hold(string $id, int $call): array
    {
        $a = $this->need($id);
        $this->assertOpen($a);
        if ($a->status !== AssemblyRules::CONVENED) {
            throw new InvalidArgumentException('Si può chiudere solo un\'assemblea convocata.');
        }
        $call = $call === 2 && $a->second_call_at !== null ? 2 : 1;
        $t = $this->tally($id, $call);
        if ($t['present'] === 0) {
            throw new InvalidArgumentException('Registra prima le presenze.');
        }
        if (! $t['quorum']['reached']) {
            throw new InvalidArgumentException('Non c\'è il numero legale ('.$t['quorum']['counted'].' su '.$t['quorum']['required'].' richiesti): se l\'assemblea è andata deserta, annullala o passa alla seconda convocazione.');
        }
        $a->update(['status' => AssemblyRules::HELD, 'call_held' => $call, 'eligible_at_close' => $t['eligible']]);
        $this->audit->record('assembly.held', 'app.assemblies', $a->id, ['call' => $call, 'present' => $t['present'], 'proxies' => $t['proxies']]);

        return $t;
    }

    // ---------- Verbale ----------

    /**
     * Crea il verbale dell'assemblea già compilato con convocazione, presenti, deleghe e numero legale, e lo collega.
     *
     * @throws InvalidArgumentException
     */
    public function createMinutes(string $id, ?string $userId = null): Minute
    {
        return $this->connection()->transaction(function () use ($id, $userId): Minute {
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['assembly:'.$id]); // il doppio clic non crea due verbali
            $a = $this->need($id);
            $this->assertOpen($a); // il verbale di un'assemblea di un anno chiuso non si crea più: va riaperto l'anno
            if ($a->status !== AssemblyRules::HELD) {
                throw new InvalidArgumentException('Il verbale si crea dopo aver chiuso l\'assemblea come «Svolta».');
            }
            if ($a->minutes_id !== null && Minute::query()->whereNull('deleted_at')->find($a->minutes_id) !== null) {
                throw new InvalidArgumentException('L\'assemblea ha già un verbale collegato.');
            }
            $t = $this->tally($id);
            $present = $this->presentIds($id);
            $byProxy = array_map(static fn (array $x): string => $x['delegator'].' (delega a '.$x['delegate'].')', $this->countedProxies($a, $present));
            $when = $t['call'] === 2 && $a->second_call_at !== null ? $a->second_call_at : $a->first_call_at;
            $m = $this->minutes->save(null, [
                'kind' => 'assembly', 'meeting_date' => $when->setTimezone('Europe/Rome')->format('Y-m-d'), 'place' => (string) $a->place, 'title' => $a->title,
                'attendees' => implode(', ', array_column($this->named($present), 'name')).($byProxy !== [] ? "\nRappresentati per delega: ".implode(', ', $byProxy) : ''),
                'agenda' => (string) $a->agenda,
                'body' => AssemblyRules::summaryLine($t['eligible'], $t['present'], $t['proxies'], $t['quorum'], $t['call'])."\n\nOrdine del giorno:\n".$a->agenda
                    ."\n\nSvolgimento e deliberazioni:\n(da compilare)",
            ], $userId);
            $a->update(['minutes_id' => $m->id]);
            $this->audit->record('assembly.minutes', 'app.assemblies', $a->id, ['minutes' => $m->id]);

            return $m;
        });
    }

    // ---------- Foglio presenze ----------

    /**
     * Il foglio presenze in CSV: tutti i soci con diritto, con presente / delegato / assente.
     *
     * @return list<list<string>> intestazione compresa
     *
     * @throws InvalidArgumentException
     */
    public function sheet(string $id): array
    {
        $this->need($id);
        $present = array_flip($this->presentIds($id));
        $given = [];
        foreach ($this->proxies($id) as $x) {
            $given[$x['delegator_id']] = $x['delegate'];
        }
        $rows = [['Cognome', 'Nome', 'Presenza', 'Delegato a']];
        foreach ($this->namedParts($this->eligibleIds()) as $p) {
            $rows[] = [$p['last'], $p['first'], isset($present[$p['id']]) ? 'Presente' : (isset($given[$p['id']]) ? 'Delegato' : 'Assente'), $given[$p['id']] ?? ''];
        }

        return $rows;
    }

    // ---------- Interni ----------

    /** 1 = mandata, 0 = già avvisato o non riuscita, -1 = senza email. */
    private function notify(Assembly $a, string $personId): int
    {
        $card = $this->people->card($personId);
        if ($card === null || ! is_string($card['email']) || filter_var($card['email'], FILTER_VALIDATE_EMAIL) === false) {
            return -1;
        }
        $email = $card['email'];
        $org = $this->context->require()->id;
        // Prima si segna (chiave unica): una sola per persona e assemblea, anche se l'invio non va.
        if ($this->connection()->table('app.reminders')->insertOrIgnore(['org_id' => $org, 'person_id' => $personId, 'kind' => self::NOTICE_KIND, 'ref' => $a->id]) === 0) {
            return 0;
        }
        try {
            [$subject, $lines] = $this->callText($a);
            MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $email), new AssemblyCallMail($subject, 'Ciao '.MailText::plain($card['first_name']).',', $lines),
                MailQueue::BULK, now()->addHours(MailQueue::BULK_RETRY_HOURS))->forFeature(Feature::AssociationLife, $org));

            return 1;
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** @return array{0: string, 1: list<string>} oggetto e righe dell'email di convocazione */
    private function callText(Assembly $a): array
    {
        $title = MailText::plain($a->title);
        $place = MailText::plain((string) $a->place);
        $lines = ['è convocata l\''.mb_strtolower(AssemblyRules::kinds()[$a->kind] ?? 'assemblea').' «'.$title.'».',
            'Prima convocazione: '.$a->first_call_at->setTimezone('Europe/Rome')->format('d/m/Y \a\l\l\e H:i').($place !== '' ? ', '.$place : '').'.'];
        if ($a->second_call_at !== null) {
            $lines[] = 'Seconda convocazione: '.$a->second_call_at->setTimezone('Europe/Rome')->format('d/m/Y \a\l\l\e H:i').'.';
        }
        $lines[] = "Ordine del giorno:\n\n".MailText::plain((string) $a->agenda);
        $secretary = $this->contacts->email();
        $area = $this->area->url('vita');
        if ($area !== null) {
            $lines[] = 'Se non puoi partecipare puoi delegare un altro socio direttamente dall\'area soci: '.$area.($secretary !== null ? ' (oppure scrivi alla segreteria, '.$secretary.')' : '');
        } elseif ($secretary !== null) {
            $lines[] = 'Se non puoi partecipare puoi delegare un altro socio: scrivi alla segreteria, '.$secretary;
        }

        return ['Convocazione: '.$title, $lines];
    }

    /** @throws InvalidArgumentException */
    private function need(string $id): Assembly
    {
        return $this->find($id) ?? throw new InvalidArgumentException('Assemblea non trovata.');
    }

    /** @throws InvalidArgumentException */
    private function assertOpen(Assembly $a): void
    {
        $this->lock->assertOpen($a->first_call_at->setTimezone('Europe/Rome')->format('Y-m-d'));
    }

    private function exists(string $personId): bool
    {
        return $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->exists();
    }

    /**
     * Il nome da mostrare per ogni persona; chi è anonimizzato o cancellato diventa «Persona anonimizzata».
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        $out = [];
        foreach ($this->namedParts($ids) as $p) {
            $out[$p['id']] = $p['name'];
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, name: string}> per cognome e nome
     */
    private function named(array $ids): array
    {
        return array_map(static fn (array $p): array => ['id' => $p['id'], 'name' => $p['name']], $this->namedParts($ids));
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, first: string, last: string, name: string}> per cognome e nome; le persone anonimizzate o cancellate vanno in fondo
     */
    private function namedParts(array $ids): array
    {
        $found = [];
        if ($ids !== []) {
            foreach ($this->connection()->table('app.people')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name', 'anonymized_at', 'deleted_at']) as $r) {
                $v = get_object_vars($r);
                if (! is_string($v['id'] ?? null)) {
                    continue;
                }
                $gone = ($v['anonymized_at'] ?? null) !== null || ($v['deleted_at'] ?? null) !== null;
                $first = $gone ? '' : (is_string($v['first_name'] ?? null) ? $v['first_name'] : '');
                $last = $gone ? '' : (is_string($v['last_name'] ?? null) ? $v['last_name'] : '');
                $found[$v['id']] = ['id' => $v['id'], 'first' => $first, 'last' => $last, 'name' => $gone ? 'Persona anonimizzata' : trim($first.' '.$last)];
            }
        }
        foreach ($ids as $id) { // persone che non ci sono più
            $found[$id] ??= ['id' => $id, 'first' => '', 'last' => '', 'name' => 'Persona anonimizzata'];
        }
        $list = array_values($found);
        usort($list, static fn (array $p, array $q): int => [$p['name'] === 'Persona anonimizzata', mb_strtolower($p['last']), mb_strtolower($p['first'])]
            <=> [$q['name'] === 'Persona anonimizzata', mb_strtolower($q['last']), mb_strtolower($q['first'])]);

        return $list;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private function strings(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }

    /** @param  array<string, mixed>  $in */
    private static function text(array $in, string $key): string
    {
        $v = $in[$key] ?? '';

        return is_string($v) ? trim($v) : '';
    }

    /** @param  array<string, mixed>  $in */
    private static function percent(array $in, string $key, int $default): int
    {
        $v = $in[$key] ?? '';

        return is_numeric($v) ? AssemblyRules::cleanPercent((int) $v) : $default;
    }

    /** Data e ora scritte dalla segreteria (ora italiana) come istante, per la colonna timestamptz. */
    private static function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $local, 'Europe/Rome') ?? throw new InvalidArgumentException('Data e ora non valide.');
    }

    private function day(?string $date): string
    {
        return $date ?? $this->today();
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
