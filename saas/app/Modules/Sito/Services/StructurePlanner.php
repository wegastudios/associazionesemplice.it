<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Byok\ByokStructureProposer;
use App\Modules\Sito\Contracts\StructureProposer;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\ProfileTemplates;
use App\Modules\Sito\Spec\SectionDefaults;
use App\Modules\Sito\Spec\SectionType;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Lo schema di prova del sito (tappa 2 del percorso guidato): ogni tentativo restituisce cinque proposte di blocchi per le
 * pagine principali, senza testi. Conta come UNA rigenerazione (restituita se l'AI fallisce). Per chiederne un nuovo giro
 * l'ente deve prima dare un feedback sulle cinque: la preferita e, a parole, cosa cambiare. Il feedback non costa niente.
 *
 * @phpstan-import-type Proposal from StructureProposer
 *
 * @phpstan-type Wizard array{step: int, status: string, since: int|null, message: string|null, round: int, proposals: list<Proposal>, feedback: array{chosen: int, note: string}|null, chosen: int|null}
 */
final readonly class StructurePlanner
{
    public const PROPOSALS = 5;

    public const NOTE_MAX = 300;

    /** Le pagine principali di ogni schema, nell'ordine: slug => titolo. */
    public const PAGES = ['home' => 'Home', 'eventi' => 'Eventi e risorse', 'diventa-socio' => 'Diventa socio', 'contatti' => 'Contatti'];

    /** La sezione che ogni pagina deve avere. */
    private const REQUIRED = ['home' => SectionType::Hero, 'eventi' => SectionType::Events, 'diventa-socio' => SectionType::Join, 'contatti' => SectionType::Contact];

    private const MAX_SECTIONS = 7;

    public function __construct(
        private OrgContext $context,
        private StructureProposer $proposer,
        private FakeStructureProposer $filler,
        private AiQuota $quota,
        private SiteEditor $editor,
        private TextGeneration $ai,
    ) {}

    /** @return Wizard */
    public static function initial(): array
    {
        return ['step' => 1, 'status' => 'idle', 'since' => null, 'message' => null, 'round' => 0, 'proposals' => [], 'feedback' => null, 'chosen' => null];
    }

    /**
     * Lo stato del percorso, null per i siti che non lo hanno (creati prima, o già finiti).
     *
     * @return Wizard|null
     */
    public static function state(Site $site): ?array
    {
        $w = $site->wizard;
        if (! is_array($w)) {
            return null;
        }
        $proposals = [];
        foreach (is_array($w['proposals'] ?? null) ? $w['proposals'] : [] as $p) {
            if (is_array($p) && is_string($p['name'] ?? null) && is_string($p['summary'] ?? null) && is_array($p['pages'] ?? null)) {
                /** @var Proposal $p */
                $proposals[] = $p;
            }
        }
        $feedback = $w['feedback'] ?? null;

        return [
            'step' => is_int($w['step'] ?? null) ? max(1, min(4, $w['step'])) : 1,
            'status' => is_string($w['status'] ?? null) ? $w['status'] : 'idle',
            'since' => is_int($w['since'] ?? null) ? $w['since'] : null,
            'message' => is_string($w['message'] ?? null) ? $w['message'] : null,
            'round' => is_int($w['round'] ?? null) ? $w['round'] : 0,
            'proposals' => $proposals,
            'feedback' => is_array($feedback) && is_int($feedback['chosen'] ?? null) && is_string($feedback['note'] ?? null) ? ['chosen' => $feedback['chosen'], 'note' => $feedback['note']] : null,
            'chosen' => is_int($w['chosen'] ?? null) ? $w['chosen'] : null,
        ];
    }

    /** Si può chiedere un giro di proposte? Il primo sempre; i successivi solo dopo il feedback sul giro scorso. */
    public static function canPropose(Site $site): bool
    {
        $w = self::state($site);

        return $w !== null && ($w['round'] === 0 || $w['feedback'] !== null);
    }

    /**
     * Chiede le proposte: il giro nuovo sostituisce il vecchio. Costa una rigenerazione, restituita se qualcosa non va.
     *
     * @throws SiteError
     */
    public function propose(Site $site, string $orgName): void
    {
        $w = self::state($site) ?? throw new SiteError('Questo sito non ha il percorso guidato.');
        if (! self::canPropose($site)) {
            throw new SiteError('Prima di chiedere nuove proposte scegli la tua preferita e scrivi cosa cambiare.');
        }
        $feedback = null;
        if ($w['feedback'] !== null && isset($w['proposals'][$w['feedback']['chosen']])) {
            $feedback = ['chosen' => $w['proposals'][$w['feedback']['chosen']], 'note' => $w['feedback']['note']];
        }
        $own = $this->ai->available() ? new ByokStructureProposer($this->ai) : null;
        $proposer = $own ?? $this->proposer;
        $profile = Profile::from($site->profile);

        DB::connection($this->context->require()->connection)->transaction(function () use ($site, $orgName, $profile, $feedback, $own, $proposer, $w): void {
            if ($own === null && ! $this->quota->consume()) {
                throw new SiteError('Hai usato tutte le rigenerazioni del mese. Ne arrivano 20 nuove il mese prossimo, oppure puoi aggiungere una ricarica.');
            }
            try {
                $raw = $proposer->propose($profile, $orgName, $site->brief, $feedback);
            } catch (RuntimeException $e) {
                throw new SiteError($own !== null ? $e->getMessage().' Non è stata consumata nessuna rigenerazione.' : 'Non è stato possibile preparare le proposte adesso. Non è stata consumata nessuna rigenerazione: riprova tra poco.');
            }
            $proposals = self::normalize($raw);
            if ($proposals === []) {
                throw new SiteError('Le proposte non erano utilizzabili. Non è stata consumata nessuna rigenerazione: riprova.');
            }
            foreach ($this->filler->propose($profile, $orgName, [], null) as $extra) {
                if (count($proposals) >= self::PROPOSALS) {
                    break;
                }
                $next = self::normalize([$extra])[0] ?? null;
                if ($next !== null) {
                    $next['name'] = self::uniqueName($next['name'], $proposals);
                    $proposals[] = $next;
                }
            }
            $site->wizard = ['step' => 2, 'status' => 'idle', 'since' => null, 'message' => null, 'round' => $w['round'] + 1, 'proposals' => $proposals, 'feedback' => null, 'chosen' => null];
            $site->save();
        });
    }

    /**
     * Il feedback sul giro: la preferita e, se vuole, cosa cambiare (poche parole). Non costa niente.
     *
     * @throws SiteError
     */
    public function feedback(Site $site, int $chosen, string $note): void
    {
        $w = self::state($site) ?? throw new SiteError('Questo sito non ha il percorso guidato.');
        if (! isset($w['proposals'][$chosen])) {
            throw new SiteError('Scegli una delle proposte.');
        }
        $note = trim(strip_tags($note));
        if (mb_strlen($note) > self::NOTE_MAX) {
            throw new SiteError('Cosa cambiare: al massimo '.self::NOTE_MAX.' caratteri.');
        }
        $site->wizard = ['feedback' => ['chosen' => $chosen, 'note' => $note]] + $w;
        $site->save();
    }

    /**
     * Si parte da questa proposta: le pagine della bozza diventano quelle dello schema, con testi segnaposto. Cambia i testi
     * e le sezioni già nella bozza: si fa una volta, prima di scrivere il sito.
     *
     * @throws SiteError
     */
    public function choose(Site $site, string $orgName, int $index): void
    {
        $w = self::state($site) ?? throw new SiteError('Questo sito non ha il percorso guidato.');
        $proposal = $w['proposals'][$index] ?? throw new SiteError('Scegli una delle proposte.');
        $pages = [];
        foreach ($proposal['pages'] as $page) {
            $sections = [];
            $used = [];
            foreach ($page['sections'] as $s) {
                $type = SectionType::from($s['type']);
                $id = $type->value;
                for ($n = 2; in_array($id, $used, true); $n++) {
                    $id = $type->value.'-'.$n;
                }
                $used[] = $id;
                $sections[] = ['id' => $id, 'type' => $type->value, 'variant' => $s['variant'], 'props' => SectionDefaults::props($type, $orgName)];
            }
            $pages[] = ['slug' => $page['slug'], 'title' => $page['title'], 'sections' => $sections];
        }
        $starter = ProfileTemplates::starter(Profile::from($site->profile), $orgName)['pages'] ?? [];
        foreach (is_array($starter) ? $starter : [] as $extra) {
            if (is_array($extra) && ($extra['slug'] ?? null) === 'tutela-minori') {
                $pages[] = $extra;
            }
        }
        $this->editor->replacePages($site, $orgName, $pages);
        $site->wizard = ['step' => 3, 'chosen' => $index] + $w;
        $site->save();
    }

    /**
     * Ripulisce le proposte dell'AI: solo le pagine principali, solo i blocchi ammessi, almeno il blocco che ogni pagina deve
     * avere, al massimo cinque.
     *
     * @param  list<array<string, mixed>>  $raw
     * @return list<Proposal>
     */
    public static function normalize(array $raw): array
    {
        $out = [];
        foreach ($raw as $item) {
            if (count($out) >= self::PROPOSALS) {
                break;
            }
            $rawPages = is_array($item['pages'] ?? null) ? $item['pages'] : [];
            $pages = [];
            foreach (self::PAGES as $slug => $title) {
                $found = [];
                foreach ($rawPages as $p) {
                    if (is_array($p) && ($p['slug'] ?? null) === $slug) {
                        $found = is_array($p['sections'] ?? null) ? $p['sections'] : [];
                    }
                }
                $sections = [];
                foreach ($found as $s) {
                    $type = is_array($s) && is_string($s['type'] ?? null) ? SectionType::tryFrom($s['type']) : null;
                    if ($type === null || ! in_array($type, SectionDefaults::proposable(), true) || count($sections) >= self::MAX_SECTIONS) {
                        continue;
                    }
                    $variant = is_array($s) && is_int($s['variant'] ?? null) ? $s['variant'] : 1;
                    $sections[] = ['type' => $type->value, 'variant' => max(1, min($type->variants(), $variant))];
                }
                $need = self::REQUIRED[$slug];
                if (! in_array($need->value, array_column($sections, 'type'), true)) {
                    $sections = $slug === 'home' ? [['type' => $need->value, 'variant' => 1], ...$sections] : [...$sections, ['type' => $need->value, 'variant' => 1]];
                }
                if ($slug === 'home' && $sections[0]['type'] !== SectionType::Hero->value) {
                    $sections = [['type' => SectionType::Hero->value, 'variant' => 1], ...array_values(array_filter($sections, static fn (array $s): bool => $s['type'] !== SectionType::Hero->value))];
                }
                $pages[] = ['slug' => $slug, 'title' => $title, 'sections' => array_slice($sections, 0, self::MAX_SECTIONS)];
            }
            $name = trim(strip_tags(is_string($item['name'] ?? null) ? $item['name'] : ''));
            $summary = trim(strip_tags(is_string($item['summary'] ?? null) ? $item['summary'] : ''));
            if (! is_array($item['pages'] ?? null) || $rawPages === []) {
                continue;
            }
            $out[] = ['name' => self::uniqueName(mb_substr($name !== '' ? $name : 'Proposta '.(count($out) + 1), 0, 30), $out), 'summary' => mb_substr($summary, 0, 120), 'pages' => $pages];
        }

        return $out;
    }

    /** @param  list<Proposal>  $taken */
    private static function uniqueName(string $name, array $taken): string
    {
        $names = array_column($taken, 'name');
        $candidate = $name;
        for ($n = 2; in_array($candidate, $names, true); $n++) {
            $candidate = mb_substr($name, 0, 26).' '.$n;
        }

        return $candidate;
    }
}
