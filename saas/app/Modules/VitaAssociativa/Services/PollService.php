<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\VitaAssociativa\Models\Poll;
use App\Modules\VitaAssociativa\Models\PollOption;
use App\Modules\VitaAssociativa\Models\PollVote;
use App\Modules\VitaAssociativa\Models\PollVoter;
use App\Modules\VitaAssociativa\Rules\PollRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Votazioni e sondaggi dei soci (dal plugin, Polls). Un voto per persona, garantito dal database; voto segreto o palese:
 * nel segreto si registra chi ha votato ma non cosa (nessuna scheda, solo il contatore dell'opzione, e nessuna riga nel
 * registro delle azioni). Le regole pure stanno in Rules\PollRules.
 *
 * Chi vota: per «tutti i soci» chi ha diritto di voto oggi (Soci\Contracts\VotingMembers, come per le assemblee); per
 * «iscritti a un'attività» i soci in regola iscritti a quella attività, anche senza diritto di voto (un sondaggio sul corso
 * è aperto a chi partecipa).
 *
 * Il chiuso è chiuso: una votazione che si apre o si chiude in un esercizio chiuso non si crea, non si modifica e non si
 * cancella.
 *
 * @phpstan-type PollRow array{id: string, kind: string, kind_label: string, title: string, question: string, opens_at: string, closes_at: string, multiple: bool, max_choices: int, secret: bool, show_results: bool, notify: bool, audience: string, activity_id: string|null, status: string, status_label: string}
 * @phpstan-type OptionRow array{id: string, label: string, votes: int}
 * @phpstan-type ResultOption array{id: string, label: string, count: int, percent: int, names: list<string>}
 */
final readonly class PollService
{
    public const MAX_QUESTION = 3000;

    public function __construct(
        private OrgContext $context,
        private DatabaseManager $db,
        private YearLock $lock,
        private AuditLog $audit,
        private VotingMembers $voters,
        private Members $members,
        private ActivityParticipants $participants,
        private Activities $activities,
    ) {}

    // ---------- Registro ----------

    /**
     * Crea o modifica. Dopo il primo voto restano modificabili solo titolo, testo, chiusura, risultati ai soci e avvisi:
     * opzioni, tipo di scelta, segretezza e chi vota non cambiano più.
     *
     * @param  array<string, mixed>  $in
     *
     * @throws InvalidArgumentException
     */
    public function save(?string $id, array $in, ?string $userId = null): Poll
    {
        $title = mb_substr(self::text($in, 'title'), 0, 190);
        if ($title === '') {
            throw new InvalidArgumentException('Scrivi il titolo.');
        }
        $opens = PollRules::parseLocal(self::text($in, 'opens_at'));
        $closes = PollRules::parseLocal(self::text($in, 'closes_at'));
        if ($opens === null || $closes === null) {
            throw new InvalidArgumentException('Indica quando si apre e quando si chiude.');
        }
        $err = PollRules::checkWindow($opens, $closes);
        if ($err !== null) {
            throw new InvalidArgumentException($err);
        }
        $kind = self::text($in, 'kind');
        $kind = isset(PollRules::kinds()[$kind]) ? $kind : 'vote';

        return $this->connection()->transaction(function () use ($id, $in, $userId, $title, $opens, $closes, $kind): Poll {
            $old = null;
            if ($id !== null) {
                // Lo stesso blocco del voto: il primo voto non arriva mentre si riscrivono le risposte.
                $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['poll:'.$id]);
                $old = $this->need($id);
                $this->assertOpen($old);
            }
            $this->lock->assertOpen(substr($opens, 0, 10)); // nemmeno si sposta o si crea dentro un anno chiuso
            $this->lock->assertOpen(substr($closes, 0, 10));
            $locked = $old !== null && $this->voteCount($old->id) > 0;
            if ($locked && $old !== null) { // con voti già dati la finestra non si sposta
                $now = $this->now();
                if ($opens !== self::local($old->opens_at) && $now >= self::local($old->opens_at)) {
                    throw new InvalidArgumentException('Ci sono già dei voti: la data di apertura non si cambia.');
                }
                if ($now >= self::local($old->closes_at) && $closes !== self::local($old->closes_at)) {
                    throw new InvalidArgumentException('La votazione è chiusa: la data di chiusura non si cambia.');
                }
            }
            $d = [
                'kind' => $kind, 'title' => $title, 'question' => mb_substr(self::text($in, 'question'), 0, self::MAX_QUESTION),
                'opens_at' => self::at($opens), 'closes_at' => self::at($closes),
                'show_results' => self::flag($in, 'show_results'), 'notify' => self::flag($in, 'notify'),
            ];
            $labels = null;
            if (! $locked) {
                $audience = self::text($in, 'audience') === PollRules::AUDIENCE_ACTIVITY ? PollRules::AUDIENCE_ACTIVITY : PollRules::AUDIENCE_MEMBERS;
                $activity = null;
                if ($audience === PollRules::AUDIENCE_ACTIVITY) {
                    $activity = self::text($in, 'activity_id');
                    if ($activity === '' || ! isset($this->activities->names([$activity])[$activity])) {
                        throw new InvalidArgumentException('Scegli l\'attività i cui iscritti possono votare.');
                    }
                }
                $multiple = self::flag($in, 'multiple');
                $raw = $in['options'] ?? [];
                $labels = PollRules::normalizeOptions(self::lines($raw));
                $max = is_numeric($in['max_choices'] ?? null) ? (int) $in['max_choices'] : 0;
                $d += [
                    'multiple' => $multiple, 'max_choices' => $multiple ? max(0, min(PollRules::MAX_OPTIONS, $max)) : 0,
                    'secret' => self::flag($in, 'secret'), 'audience' => $audience, 'activity_id' => $activity,
                ];
            }
            if ($old !== null) {
                $old->update($d);
                $poll = $old;
            } else {
                $poll = Poll::query()->create($d + ['created_by' => $userId]);
            }
            if ($labels !== null) {
                PollOption::query()->where('poll_id', $poll->id)->delete();
                foreach ($labels as $i => $label) {
                    PollOption::query()->create(['poll_id' => $poll->id, 'label' => $label, 'sort_order' => $i, 'votes' => 0]);
                }
            }
            $this->audit->record($old !== null ? 'poll.updated' : 'poll.created', 'app.polls', $poll->id, ['kind' => $kind, 'opens_at' => $opens, 'closes_at' => $closes]);

            return $poll;
        });
    }

    /** @throws InvalidArgumentException */
    public function delete(string $id): void
    {
        $p = $this->need($id);
        $this->assertOpen($p);
        $p->update(['deleted_at' => now()]);
        $this->audit->record('poll.deleted', 'app.polls', $p->id);
    }

    public function find(string $id): ?Poll
    {
        return Poll::query()->whereNull('deleted_at')->find($id);
    }

    /** @return list<PollRow> dalla più recente */
    public function all(): array
    {
        return array_values(Poll::query()->whereNull('deleted_at')->orderByDesc('opens_at')->orderByDesc('id')->get()
            ->map(fn (Poll $p): array => $this->row($p))->all());
    }

    /** @return PollRow */
    public function row(Poll $p): array
    {
        $status = PollRules::status(self::local($p->opens_at), self::local($p->closes_at), $this->now());

        return [
            'id' => $p->id, 'kind' => $p->kind, 'kind_label' => PollRules::kinds()[$p->kind] ?? $p->kind, 'title' => $p->title,
            'question' => (string) $p->question, 'opens_at' => PollRules::toLocal(self::local($p->opens_at)), 'closes_at' => PollRules::toLocal(self::local($p->closes_at)),
            'multiple' => $p->multiple, 'max_choices' => $p->max_choices, 'secret' => $p->secret, 'show_results' => $p->show_results, 'notify' => $p->notify,
            'audience' => $p->audience, 'activity_id' => $p->activity_id, 'status' => $status, 'status_label' => PollRules::statusLabels()[$status] ?? $status,
        ];
    }

    /** @return list<OptionRow> */
    public function options(string $pollId): array
    {
        return array_values(PollOption::query()->where('poll_id', $pollId)->orderBy('sort_order')->orderBy('id')->get()
            ->map(static fn (PollOption $o): array => ['id' => $o->id, 'label' => $o->label, 'votes' => $o->votes])->all());
    }

    public function voteCount(string $pollId): int
    {
        return PollVoter::query()->where('poll_id', $pollId)->count();
    }

    // ---------- Chi può votare ----------

    /** @return list<string> gli id delle persone con diritto di votare in questa votazione */
    public function eligibleIds(Poll $p): array
    {
        $today = $this->today();
        if ($p->audience !== PollRules::AUDIENCE_ACTIVITY || $p->activity_id === null) {
            return $this->voters->ids($today);
        }
        $active = array_flip($this->members->activeIds($today));

        return array_values(array_filter($this->participants->enrolled($p->activity_id, $today), static fn (string $id): bool => isset($active[$id])));
    }

    public function isEligible(Poll $p, string $personId): bool
    {
        if ($p->audience !== PollRules::AUDIENCE_ACTIVITY || $p->activity_id === null) {
            return $this->voters->isVoter($personId, $this->today());
        }

        return $this->members->isActive($personId, $this->today()) && in_array($personId, $this->participants->enrolled($p->activity_id, $this->today()), true);
    }

    public function hasVoted(string $pollId, string $personId): bool
    {
        return PollVoter::query()->where('poll_id', $pollId)->where('person_id', $personId)->exists();
    }

    // ---------- Voto ----------

    /**
     * Registra il voto di una persona. Il database non accetta due voti della stessa persona: se due richieste arrivano
     * insieme, passa una sola.
     *
     * @param  list<string>  $choices  gli id delle opzioni scelte
     *
     * @throws InvalidArgumentException
     */
    public function vote(string $pollId, string $personId, array $choices): void
    {
        $this->connection()->transaction(function () use ($pollId, $personId, $choices): void {
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['poll:'.$pollId]);
            $p = $this->need($pollId);
            $status = PollRules::status(self::local($p->opens_at), self::local($p->closes_at), $this->now());
            $why = PollRules::cannotVoteReason($status, $this->isEligible($p, $personId), $this->hasVoted($pollId, $personId));
            if ($why !== '') {
                throw new InvalidArgumentException($why);
            }
            $valid = array_map(static fn (array $o): string => $o['id'], $this->options($pollId));
            $mine = PollRules::checkChoices($p->multiple, $p->max_choices, $choices, $valid);
            PollVoter::query()->create(['poll_id' => $pollId, 'person_id' => $personId, 'voted_at' => now()]); // il blocco di sopra e l'unicità del database: un voto solo
            foreach ($mine as $optionId) { // contatore dell'opzione: nel voto segreto è l'unica traccia della scelta
                if (PollOption::query()->where('poll_id', $pollId)->whereKey($optionId)->increment('votes') !== 1) {
                    throw new InvalidArgumentException('Il voto non è stato registrato: riprova.');
                }
            }
            foreach (PollRules::ballotRows($pollId, $p->secret, $personId, $mine) as $row) { // solo nel voto palese
                PollVote::query()->create(['poll_id' => $pollId, 'option_id' => (string) $row['option_id'], 'person_id' => $personId]);
            }
            // Nessuna riga nel registro azioni: conterrebbe utente e ora del voto, e nel voto segreto romperebbe il segreto.
        });
    }

    // ---------- Risultati ----------

    /**
     * @return array{options: list<ResultOption>, voters: int, eligible: int, total: int, winners: list<string>}
     *
     * @throws InvalidArgumentException
     */
    public function results(string $pollId, bool $withNames = false): array
    {
        $p = $this->need($pollId);
        $opts = $this->options($pollId);
        $votes = [];
        foreach ($opts as $o) { // i contatori delle opzioni: valgono sia per il voto segreto sia per il palese
            $votes = array_merge($votes, array_fill(0, $o['votes'], $o['id']));
        }
        $tally = PollRules::tally(array_map(static fn (array $o): string => $o['id'], $opts), $votes);
        $voters = $this->voteCount($pollId);
        $names = [];
        if ($withNames && ! $p->secret) {
            $who = $this->namesOf(array_values(array_unique(self::strings(PollVote::query()->where('poll_id', $pollId)->pluck('person_id')->all()))));
            foreach (PollVote::query()->where('poll_id', $pollId)->get() as $v) {
                $names[$v->option_id][] = $who[$v->person_id] ?? 'Persona anonimizzata';
            }
            foreach ($names as &$list) {
                sort($list);
            }
            unset($list);
        }
        $out = [];
        foreach ($opts as $o) {
            $count = $tally[$o['id']] ?? 0;
            $out[] = ['id' => $o['id'], 'label' => $o['label'], 'count' => $count, 'percent' => PollRules::percent($count, $voters), 'names' => $names[$o['id']] ?? []];
        }

        return [
            'options' => $out, 'voters' => $voters, 'eligible' => count($this->eligibleIds($p)), 'total' => array_sum($tally),
            'winners' => array_map(strval(...), PollRules::winners($tally)),
        ];
    }

    /**
     * Chi ha votato (non cosa), per la segreteria.
     *
     * @return list<string>
     */
    public function voterNames(string $pollId): array
    {
        $ids = self::strings(PollVoter::query()->where('poll_id', $pollId)->pluck('person_id')->all());
        $who = $this->namesOf($ids);
        $names = array_map(static fn (string $id): string => $who[$id] ?? 'Persona anonimizzata', $ids);
        sort($names);

        return $names;
    }

    // ---------- Interni ----------

    /**
     * @param  list<string>  $ids
     * @return array<string, string> id => nome; chi è anonimizzato o cancellato manca (diventa «Persona anonimizzata»)
     */
    private function namesOf(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach ($this->connection()->table('app.people')->whereIn('id', $ids)->whereNull('anonymized_at')->whereNull('deleted_at')->get(['id', 'first_name', 'last_name']) as $r) {
            $v = get_object_vars($r);
            if (is_string($v['id'] ?? null)) {
                $out[$v['id']] = trim((is_string($v['first_name'] ?? null) ? $v['first_name'] : '').' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : ''));
            }
        }

        return $out;
    }

    /** @throws InvalidArgumentException */
    private function need(string $id): Poll
    {
        return $this->find($id) ?? throw new InvalidArgumentException('Votazione non trovata.');
    }

    /** @throws InvalidArgumentException */
    private function assertOpen(Poll $p): void
    {
        $this->lock->assertOpen(substr(self::local($p->opens_at), 0, 10));
        $this->lock->assertOpen(substr(self::local($p->closes_at), 0, 10));
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values): array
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
    private static function flag(array $in, string $key): bool
    {
        $v = $in[$key] ?? false;

        return $v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'true';
    }

    /**
     * Le risposte, da un elenco o da un testo con una risposta per riga.
     *
     * @return list<string>
     */
    private static function lines(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : (preg_split('/\r\n|\n|\r/', is_string($raw) ? $raw : '') ?: []);

        return array_values(array_filter($list, is_string(...)));
    }

    /** L'istante in ora italiana, «Y-m-d H:i:s». */
    private static function local(CarbonImmutable $at): string
    {
        return $at->setTimezone('Europe/Rome')->format('Y-m-d H:i:s');
    }

    /** Data e ora scritte dalla segreteria (ora italiana) come istante, per la colonna timestamptz. */
    private static function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $local, 'Europe/Rome') ?? throw new InvalidArgumentException('Data e ora non valide.');
    }

    private function now(): string
    {
        return now('Europe/Rome')->format('Y-m-d H:i:s');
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
