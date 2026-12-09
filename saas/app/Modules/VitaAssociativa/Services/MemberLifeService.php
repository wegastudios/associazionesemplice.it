<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\Members;
use App\Modules\VitaAssociativa\Contracts\MemberLife;
use App\Modules\VitaAssociativa\Models\Assembly;
use App\Modules\VitaAssociativa\Models\Poll;
use App\Modules\VitaAssociativa\Rules\AssemblyRules;
use App\Modules\VitaAssociativa\Rules\ConventionRules;
use App\Modules\VitaAssociativa\Rules\DocumentRules;
use App\Modules\VitaAssociativa\Rules\PollRules;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Vita associativa per l'area soci. Appoggia tutto ai servizi della segreteria (stesse regole, stessi controlli):
 * qui si decide solo cosa vede il socio e con quali limiti. Il voto è sempre personale: chi ha una delega la usa
 * in assemblea, non nelle votazioni online.
 */
final readonly class MemberLifeService implements MemberLife
{
    /** Giorni in cui un'assemblea svolta o una votazione chiusa restano visibili al socio. */
    public const RECENT_DAYS = 60;

    public function __construct(
        private AddOns $addOns,
        private OrgContext $context,
        private DatabaseManager $db,
        private Members $members,
        private AssemblyService $assemblies,
        private PollService $polls,
        private ConventionService $conventions,
        private DocumentService $documents,
        private ImageStore $images,
    ) {}

    public function enabled(): bool
    {
        return $this->addOns->enabled(Feature::AssociationLife, $this->context->require()->id);
    }

    // ---------- Assemblee e deleghe ----------

    public function assemblies(string $personId): array
    {
        $this->need();
        $eligible = $this->assemblies->isEligible($personId);
        $since = now()->subDays(self::RECENT_DAYS);
        $out = [];
        foreach (Assembly::query()->whereNull('deleted_at')->whereIn('status', [AssemblyRules::CONVENED, AssemblyRules::HELD])->where('first_call_at', '>=', $since)->orderBy('first_call_at')->orderBy('id')->get() as $a) {
            $row = AssemblyService::row($a);
            $mine = null;
            $received = [];
            foreach ($this->assemblies->proxies($a->id) as $p) {
                if ($p['delegator_id'] === $personId) {
                    $mine = $p;
                }
                if ($p['delegate_id'] === $personId) {
                    $received[] = $p['delegator'];
                }
            }
            $pending = $mine === null ? $this->assemblies->pendingText($a->id, $personId) : null;
            $convened = $a->status === AssemblyRules::CONVENED;
            $out[] = [
                'id' => $a->id, 'title' => $row['title'], 'kind_label' => $row['kind_label'], 'first_call_at' => $row['first_call_at'], 'second_call_at' => $row['second_call_at'],
                'place' => $row['place'], 'agenda' => $row['agenda'], 'status' => $row['status'], 'status_label' => $row['status_label'],
                'eligible' => $eligible, 'delegated_to' => $mine['delegate_id'] ?? null, 'delegated_to_name' => $mine['delegate'] ?? null, 'pending_delegate' => $pending, 'received_from' => $received,
                'can_delegate' => $convened && $eligible && $mine === null && $pending === null && $received === [],
            ];
        }

        return $out;
    }

    public function delegate(string $assemblyId, string $personId, string $delegateName): bool
    {
        $this->need();
        $typed = self::normalize($delegateName);
        if ($typed === '') {
            throw new InvalidArgumentException('Scrivi il nome e il cognome di chi vuoi delegare.');
        }
        $match = $this->matchVoter($typed, $personId);
        if ($match !== null) {
            try {
                $this->assemblies->addProxy($assemblyId, $personId, $match, false, null);

                return true;
            } catch (InvalidArgumentException) {
                // Il motivo del rifiuto non si dice: rivelerebbe che il nome è di un socio. Si controlla comunque il resto (assemblea, diritto di voto).
                $this->assemblies->requestProxy($assemblyId, $personId, $delegateName);

                return false;
            }
        }
        $this->assemblies->requestProxy($assemblyId, $personId, $delegateName);

        return false;
    }

    /** L'unico socio con diritto di voto (non chi chiede) il cui nome coincide esattamente, senza badare a maiuscole e spazi. */
    private function matchVoter(string $typed, string $personId): ?string
    {
        $ids = array_values(array_filter($this->assemblies->eligibleIds(), static fn (string $id): bool => $id !== $personId));
        if ($ids === []) {
            return null;
        }
        $found = [];
        foreach ($this->db->connection($this->context->require()->connection)->table('app.people')->whereIn('id', $ids)->whereNull('deleted_at')->whereNull('anonymized_at')->get(['id', 'first_name', 'last_name']) as $r) {
            $v = get_object_vars($r);
            $first = is_string($v['first_name'] ?? null) ? $v['first_name'] : '';
            $last = is_string($v['last_name'] ?? null) ? $v['last_name'] : '';
            if (is_string($v['id'] ?? null) && in_array($typed, [self::normalize($first.' '.$last), self::normalize($last.' '.$first)], true)) {
                $found[] = $v['id'];
            }
        }

        return count($found) === 1 ? $found[0] : null; // due omonimi: non si indovina, decide la segreteria
    }

    private static function normalize(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    public function revokeDelegation(string $assemblyId, string $personId): void
    {
        $this->need();
        $this->assemblies->revokeProxy($assemblyId, $personId);
    }

    // ---------- Votazioni ----------

    public function polls(string $personId): array
    {
        $this->need();
        $out = [];
        $since = now()->subDays(self::RECENT_DAYS);
        foreach (Poll::query()->whereNull('deleted_at')->where('closes_at', '>=', $since)->orderByDesc('opens_at')->orderByDesc('id')->get() as $p) {
            if (! $this->polls->isEligible($p, $personId)) {
                continue;
            }
            $row = $this->polls->row($p);
            if ($row['status'] === PollRules::UPCOMING) {
                continue;
            }
            $voted = $this->polls->hasVoted($p->id, $personId);
            $showResults = $row['status'] === PollRules::CLOSED && $row['show_results'];
            $results = $showResults ? $this->polls->results($p->id) : null;
            $byId = [];
            foreach ($results['options'] ?? [] as $o) {
                $byId[$o['id']] = $o;
            }
            $options = [];
            foreach ($this->polls->options($p->id) as $o) {
                $options[] = ['id' => $o['id'], 'label' => $o['label'], 'count' => $byId[$o['id']]['count'] ?? 0, 'percent' => $byId[$o['id']]['percent'] ?? 0];
            }
            $out[] = [
                'id' => $p->id, 'title' => $row['title'], 'question' => $row['question'], 'kind_label' => $row['kind_label'], 'closes_at' => $row['closes_at'],
                'multiple' => $row['multiple'], 'max_choices' => $row['max_choices'], 'secret' => $row['secret'], 'status' => $row['status'],
                'voted' => $voted, 'can_vote' => $row['status'] === PollRules::OPEN && ! $voted, 'options' => $options, 'results' => $showResults, 'voters' => $results['voters'] ?? 0,
            ];
        }

        return $out;
    }

    public function vote(string $pollId, string $personId, array $choices): void
    {
        $this->need();
        $this->polls->vote($pollId, $personId, $choices);
    }

    // ---------- Convenzioni ----------

    public function conventions(string $personId): array
    {
        $this->need();
        $type = $this->typeOf($personId);
        $active = $this->members->isActive($personId, $this->today());
        $out = [];
        foreach ($this->conventions->valid() as $c) {
            if (! ConventionRules::isEntitled($c['audience'], $c['types'], $type, $active)) {
                continue;
            }
            $out[] = [
                'id' => $c['id'], 'name' => $c['name'], 'category' => $c['category'], 'benefit' => $c['benefit'], 'terms' => $c['terms'], 'valid_from' => $c['valid_from'], 'valid_to' => $c['valid_to'],
                'address' => $c['address'], 'phone' => $c['phone'], 'email' => $c['email'], 'website' => $c['website'], 'code' => $c['code'], 'has_image' => $c['has_image'],
            ];
        }

        return $out;
    }

    public function conventionLogo(string $conventionId, string $personId): StreamedResponse
    {
        $this->need();
        $allowed = array_column($this->conventions($personId), 'id');
        $c = in_array($conventionId, $allowed, true) ? $this->conventions->find($conventionId) : null;
        if ($c === null || $c->image_path === null) {
            throw new InvalidArgumentException('Immagine non trovata.');
        }

        return $this->images->open($c);
    }

    // ---------- Documenti ----------

    public function documents(string $personId): array
    {
        $this->need();
        $active = $this->members->isActive($personId, $this->today());
        $out = [];
        foreach ($this->documents->all() as $d) {
            if (! DocumentRules::canRead($d['visibility'], false, $active)) {
                continue;
            }
            $out[] = ['id' => $d['id'], 'title' => $d['title'], 'category' => $d['category'], 'doc_date' => $d['doc_date'], 'description' => $d['description'], 'file_name' => $d['file_name'], 'size' => $d['size']];
        }

        return $out;
    }

    public function openDocument(string $documentId, string $personId): StreamedResponse
    {
        $this->need();
        $allowed = array_column($this->documents($personId), 'id');
        if (! in_array($documentId, $allowed, true)) {
            throw new InvalidArgumentException('Documento non trovato.');
        }

        return $this->documents->download($documentId);
    }

    // ---------- Interni ----------

    /** @throws InvalidArgumentException */
    private function need(): void
    {
        if (! $this->enabled()) {
            throw new InvalidArgumentException('Funzione non disponibile.');
        }
    }

    private function typeOf(string $personId): string
    {
        $t = $this->db->connection($this->context->require()->connection)->table('app.people')->where('id', $personId)->whereNull('deleted_at')->whereNull('anonymized_at')->value('type');

        return is_string($t) ? $t : '';
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }
}
