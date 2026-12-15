<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Contracts\ImageGeneration;
use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Generator\WhatsappNumber;
use App\Modules\Sito\Jobs\ProposeStructures;
use App\Modules\Sito\Jobs\RegenerateSite;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAsset;
use App\Modules\Sito\Services\AiQuota;
use App\Modules\Sito\Services\LogoColors;
use App\Modules\Sito\Services\PublishService;
use App\Modules\Sito\Services\Questionnaire;
use App\Modules\Sito\Services\SiteAssets;
use App\Modules\Sito\Services\SiteEditor;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteModules;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Services\SiteServices;
use App\Modules\Sito\Services\SiteStats;
use App\Modules\Sito\Services\SiteTransparency;
use App\Modules\Sito\Services\StructurePlanner;
use App\Modules\Sito\Spec\Palette;
use App\Modules\Sito\Spec\Profile;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PlainResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Siti dell'associazione nel gestionale: elenco e creazione, editor dei testi con anteprima. */
final readonly class SitesController
{
    public function __construct(
        private SiteService $sites,
        private SiteEditor $editor,
        private AiQuota $quota,
        private PublishService $publisher,
        private SiteAssets $assets,
        private SiteStats $stats,
        private TextGeneration $ai,
        private ImageGeneration $imageAi,
        private CurrentOperator $operator,
        private OrgContext $context,
        private SiteServices $services,
        private SiteModules $modules,
        private SiteTransparency $transparency,
        private StructurePlanner $planner,
        private AddOns $addOns,
    ) {}

    public function index(): Response
    {
        $orgId = $this->context->require()->id;

        return Inertia::render('Sito/Elenco', [
            'sites' => Site::query()->orderBy('created_at')->get()->map(static fn (Site $s): array => [
                'id' => $s->id, 'label' => $s->label, 'subdomain' => $s->subdomain, 'status' => $s->status, 'profile' => $s->profile,
            ])->values()->all(),
            'allowed' => $this->sites->allowed($orgId),
            'profiles' => array_map(static fn (Profile $p): array => ['value' => $p->value, 'label' => match ($p) {
                Profile::Aps => 'Associazione culturale o di promozione sociale',
                Profile::Asd => 'Società o associazione sportiva',
                Profile::Odv => 'Organizzazione di volontariato',
            }], Profile::cases()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'label' => ['required', 'string', 'max:120'],
            'profile' => ['required', 'string', 'in:aps,asd,odv'],
            'subdomain' => ['required', 'string', 'max:63'],
        ]));
        try {
            $site = $this->sites->create(Input::string($data, 'label'), Profile::from(Input::string($data, 'profile')), strtolower(trim(Input::string($data, 'subdomain'))));
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['subdomain' => $e->getMessage()]);
        }

        return redirect('/gestionale/sito/'.$site->id);
    }

    public function show(string $site): Response
    {
        $model = Site::query()->findOrFail($site);
        $spec = $this->editor->draft($model, $this->orgName());

        return Inertia::render('Sito/Editor', [
            'site' => ['id' => $model->id, 'label' => $model->label, 'subdomain' => $model->subdomain, 'status' => $model->status, 'customDomain' => $model->custom_domain, 'stats' => $model->stats_enabled, 'statsConsent' => $model->stats_consent, 'regen' => self::regenState($model)],
            'pages' => $this->editor->editable($spec),
            'questions' => Questionnaire::questions(Profile::from($model->profile)),
            'brief' => (object) $model->brief,
            'remaining' => $this->quota->remaining(),
            'versions' => $this->publisher->versions($model),
            'assets' => $this->assetList($model),
            'slots' => $this->editor->imageSlots($spec),
            'ownKey' => $this->ai->available(),
            'aiFeature' => $this->addOns->enabled(Feature::AiByok),
            'imageAi' => $this->imageAi->available(),
            'ownDomain' => $this->sites->ownDomain(),
            'visits' => $this->stats->summary($model->id),
            'services' => $this->services->panel($model),
            'modules' => $this->modules->panel($model->org_id, $model->id),
            'transparency' => $this->transparency->panel(),
            'wizard' => $this->wizardPanel($model),
            'addable' => $this->editor->addable(),
            'theme' => $this->editor->theme($model, $this->orgName()) + ['suggested' => $this->logoColors($model)],
            'whatsapp' => ['on' => $this->editor->hasWhatsapp($model, $this->orgName()), 'number' => WhatsappNumber::from($this->editor->identity($this->orgName())->phone)],
        ]);
    }

    /** Precompila nella bozza la pagina «Trasparenza» con i contributi pubblici dell'anno. */
    public function prepareTransparency(Request $request, string $site): RedirectResponse
    {
        $request->validate(['year' => ['required', 'integer', 'between:2000,2100']]);
        try {
            $left = $this->transparency->prepare(Site::query()->findOrFail($site), $this->orgName(), $request->integer('year'));
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['transparency' => $e->getMessage()]);
        }

        return back()->with('status', $left > 0 ? "Bozza pronta, ma {$left} voci non ci stanno: aggiungile in un documento a parte." : 'Bozza pronta: controllala e pubblica il sito.');
    }

    public function removeTransparency(string $site): RedirectResponse
    {
        $this->editor->setTransparency(Site::query()->findOrFail($site), $this->orgName(), null);

        return back();
    }

    public function setBrief(Request $request, string $site): RedirectResponse
    {
        $model = Site::query()->findOrFail($site);
        $answers = $request->input('brief');
        $model->brief = Questionnaire::clean(Profile::from($model->profile), is_array($answers) ? $answers : []);
        $model->save();

        return back();
    }

    /** Mette in coda la riscrittura della bozza con l'AI (le risposte del questionario si leggono dal sito) e subito risponde. */
    public function regenerate(Request $request, string $site): RedirectResponse
    {
        $request->validate([
            'instruction' => ['nullable', 'string', 'max:1000'],
            'page' => ['nullable', 'string', 'max:60', 'required_with:section'], 'section' => ['nullable', 'string', 'max:40', 'required_with:page'],
        ]);
        if (config('saas.site.require_own_key') === true && ! DemoScale::restricted() && ! $this->ai->available()) {
            throw ValidationException::withMessages(['regenerate' => $this->addOns->enabled(Feature::AiByok)
                ? 'Per far scrivere il sito all\'AI serve la tua chiave AI: aggiungila in Gestione → AI con la tua chiave. Non consumi nessuna rigenerazione.'
                : 'La scrittura del sito con l\'AI non è ancora disponibile. Non consumi nessuna rigenerazione.']);
        }
        $model = Site::query()->findOrFail($site);
        if (self::regenRunning($model)) {
            throw ValidationException::withMessages(['regenerate' => 'La riscrittura è già in corso: ci vuole qualche minuto.']);
        }
        $given = $request->input('instruction');
        $instruction = is_string($given) ? trim($given) : '';
        $wizard = StructurePlanner::state($model);
        if ($wizard !== null && $wizard['step'] === 3) {
            $model->wizard = ['step' => 4] + (is_array($model->wizard) ? $model->wizard : []);
        }
        $model->regen_status = 'running';
        $model->regen_message = null;
        $model->regen_started_at = now()->toImmutable();
        $model->save();
        $page = $request->input('page');
        $section = $request->input('section');
        $only = is_string($page) && is_string($section) ? ['page' => $page, 'section' => $section] : null;
        RegenerateSite::dispatch($this->context->require()->id, $model->id, $this->orgName(), $instruction !== '' ? $instruction : null, $only);

        return back();
    }

    /** In corso da meno di dieci minuti (oltre, il lavoro si considera perso). */
    private static function regenRunning(Site $site): bool
    {
        return $site->regen_status === 'running' && $site->regen_started_at !== null && $site->regen_started_at->isAfter(now()->subMinutes(10));
    }

    /** @return array{status: string, message: string|null} */
    private static function regenState(Site $site): array
    {
        if ($site->regen_status === 'running' && ! self::regenRunning($site)) {
            return ['status' => 'failed', 'message' => 'La riscrittura non è andata a buon fine: riprova.'];
        }

        return ['status' => $site->regen_status, 'message' => $site->regen_message];
    }

    public function setText(Request $request, string $site): RedirectResponse
    {
        $data = Input::of($request->validate([
            'page' => ['required', 'string', 'max:60'], 'section' => ['required', 'string', 'max:40'],
            'path' => ['required', 'string', 'max:60', 'regex:/^[a-z_]+(\.\d{1,2}\.[a-z_]+)?$/'], 'value' => ['nullable', 'string', 'max:3000'],
        ]));
        try {
            $this->editor->setText(Site::query()->findOrFail($site), $this->orgName(), Input::string($data, 'page'), Input::string($data, 'section'), Input::string($data, 'path'), Input::string($data, 'value'));
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['value' => $e->getMessage()]);
        }

        return back();
    }

    public function setLocked(Request $request, string $site): RedirectResponse
    {
        $data = Input::of($request->validate([
            'page' => ['required', 'string', 'max:60'], 'section' => ['required', 'string', 'max:40'], 'locked' => ['required', 'boolean'],
        ]));
        try {
            $this->editor->setLocked(Site::query()->findOrFail($site), $this->orgName(), Input::string($data, 'page'), Input::string($data, 'section'), Input::bool($data, 'locked', false));
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['section' => $e->getMessage()]);
        }

        return back();
    }

    /** Sceglie (o toglie, con «asset» vuoto) l'immagine di un posto di una sezione, tra quelle caricate per questo sito. */
    public function setImage(Request $request, string $site): RedirectResponse
    {
        $data = Input::of($request->validate([
            'page' => ['required', 'string', 'max:60'], 'section' => ['required', 'string', 'max:40'],
            'path' => ['required', 'string', 'max:20', 'regex:/^(image|items\.\d{1,2}\.image)$/'], 'asset' => ['nullable', 'uuid'],
        ]));
        $model = Site::query()->findOrFail($site);
        $assetId = $request->input('asset');
        try {
            $asset = is_string($assetId) && $assetId !== '' ? $this->assets->find($model, $assetId) : null;
            if (is_string($assetId) && $assetId !== '' && $asset === null) {
                throw new SiteError('Immagine non trovata.');
            }
            $this->editor->setImage($model, $this->orgName(), Input::string($data, 'page'), Input::string($data, 'section'), Input::string($data, 'path'), $asset?->id, $asset->alt ?? '');
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['image_slot' => $e->getMessage()]);
        }

        return back();
    }

    /** Aggiunge un'immagine alla libreria del sito: viene ricodificata e contata nello spazio del piano. */
    public function addImage(Request $request, string $site): RedirectResponse
    {
        $request->validate(['image' => ['required', 'file', 'max:8192'], 'alt' => ['nullable', 'string', 'max:200']]);
        $file = $request->file('image');
        $raw = $file instanceof UploadedFile ? file_get_contents($file->getRealPath()) : false;
        $alt = $request->input('alt');
        try {
            if ($raw === false) {
                throw new SiteError('Non è stato possibile leggere il file.');
            }
            $this->assets->add(Site::query()->findOrFail($site), $raw, is_string($alt) ? $alt : '');
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        }

        return back();
    }

    /** Fa creare un'immagine o un logo all'AI con la chiave dell'associazione (solo OpenAI e Gemini) e la mette nella libreria. */
    public function generateImage(Request $request, string $site): RedirectResponse
    {
        $request->validate(['prompt' => ['required', 'string', 'max:1000'], 'alt' => ['nullable', 'string', 'max:200']]);
        $prompt = $request->input('prompt');
        $alt = $request->input('alt');
        $model = Site::query()->findOrFail($site);
        try {
            $image = $this->imageAi->generate(is_string($prompt) ? $prompt : '');
            $this->assets->add($model, $image->bytes, is_string($alt) && trim($alt) !== '' ? $alt : (is_string($prompt) ? mb_substr($prompt, 0, 200) : ''));
        } catch (AiError|SiteError $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        }

        return back();
    }

    /** L'immagine per l'anteprima del gestionale (solo chi gestisce il sito). */
    public function image(string $site, string $asset): PlainResponse
    {
        $row = $this->assets->find(Site::query()->findOrFail($site), $asset);
        $bytes = $row !== null ? $this->assets->bytes($row) : null;
        if ($row === null || $bytes === null) {
            abort(404);
        }

        return new PlainResponse($bytes, 200, ['Content-Type' => $row->mime, 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function removeImage(string $site, string $asset): RedirectResponse
    {
        try {
            $this->assets->remove(Site::query()->findOrFail($site), $asset);
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        }

        return back();
    }

    public function publish(Request $request, string $site): RedirectResponse
    {
        $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $note = $request->input('note');
        try {
            $this->publisher->publish(Site::query()->findOrFail($site), $this->orgName(), is_string($note) && trim($note) !== '' ? $note : null, $this->operator->get()?->userId);
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['publish' => $e->getMessage()]);
        }

        return back();
    }

    /** Dà o toglie al sito l'indirizzo proprio già verificato dell'associazione. */
    public function setDomain(Request $request, string $site): RedirectResponse
    {
        $request->validate(['use' => ['required', 'boolean']]);
        try {
            $this->sites->useOwnDomain(Site::query()->findOrFail($site), $request->boolean('use'));
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['domain' => $e->getMessage()]);
        }

        return back();
    }

    /** Palette e colore principale del marchio. */
    public function setColors(Request $request, string $site): RedirectResponse
    {
        $request->validate(['palette' => ['nullable', 'string', 'in:'.implode(',', array_column(Palette::cases(), 'value'))], 'primary' => ['nullable', 'string', 'max:20'], 'reset' => ['sometimes', 'boolean']]);
        $model = Site::query()->findOrFail($site);
        $name = $this->orgName();
        try {
            if ($request->filled('palette')) {
                $this->editor->setPalette($model, $name, $request->string('palette')->toString());
            }
            $done = null;
            if ($request->boolean('reset')) {
                $this->editor->setBrandColor($model, $name, null);
            } elseif ($request->filled('primary')) {
                $done = $this->editor->setBrandColor($model, $name, $request->string('primary')->toString());
            }
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['colors' => $e->getMessage()]);
        }

        return back()->with('status', $done !== null && $done['changed'] ? 'Colore salvato, un po\' più scuro ('.$done['color'].') perché il testo resti leggibile.' : null);
    }

    /** Mette in coda le cinque proposte di schema (lo fa l'AI, ci vuole qualche minuto). */
    public function proposeStructures(string $site): RedirectResponse
    {
        $model = Site::query()->findOrFail($site);
        if (! StructurePlanner::canPropose($model)) {
            throw ValidationException::withMessages(['wizard' => 'Prima di chiedere nuove proposte scegli la tua preferita e scrivi cosa cambiare.']);
        }
        $state = StructurePlanner::state($model);
        if ($state !== null && self::wizardRunning($state)) {
            throw ValidationException::withMessages(['wizard' => 'Le proposte sono già in preparazione: ci vuole qualche minuto.']);
        }
        $wizard = is_array($model->wizard) ? $model->wizard : StructurePlanner::initial();
        $model->wizard = ['status' => 'running', 'since' => now()->getTimestamp(), 'message' => null] + $wizard;
        $model->save();
        ProposeStructures::dispatch($this->context->require()->id, $model->id, $this->orgName());

        return back();
    }

    public function structureFeedback(Request $request, string $site): RedirectResponse
    {
        $request->validate(['chosen' => ['required', 'integer', 'between:0,4'], 'note' => ['nullable', 'string', 'max:'.StructurePlanner::NOTE_MAX]]);
        try {
            $this->planner->feedback(Site::query()->findOrFail($site), $request->integer('chosen'), $request->string('note')->toString());
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['wizard' => $e->getMessage()]);
        }

        return back();
    }

    public function chooseStructure(Request $request, string $site): RedirectResponse
    {
        $request->validate(['chosen' => ['required', 'integer', 'between:0,4']]);
        try {
            $this->planner->choose(Site::query()->findOrFail($site), $this->orgName(), $request->integer('chosen'));
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['wizard' => $e->getMessage()]);
        }

        return back();
    }

    /** Chi non vuole il percorso lo lascia: resta l'editor di sempre. */
    public function leaveWizard(string $site): RedirectResponse
    {
        $model = Site::query()->findOrFail($site);
        $model->wizard = null;
        $model->save();

        return back();
    }

    /**
     * Il percorso guidato com'è da mostrare (null se il sito non lo ha).
     *
     * @return array<string, mixed>|null
     */
    private function wizardPanel(Site $site): ?array
    {
        $w = StructurePlanner::state($site);
        if ($w === null) {
            return null;
        }
        if (self::wizardRunning($w) === false && $w['status'] === 'running') {
            $w['status'] = 'failed';
            $w['message'] = 'Le proposte non sono arrivate: riprova.';
        }
        $proposals = [];
        foreach ($w['proposals'] as $p) {
            $proposals[] = ['name' => $p['name'], 'summary' => $p['summary'], 'pages' => array_map(fn (array $page): array => [
                'title' => $page['title'], 'sections' => array_map(fn (array $s): string => $this->editor->typeLabel($s['type']), $page['sections']),
            ], $p['pages'])];
        }

        return ['step' => $w['step'], 'status' => $w['status'], 'message' => $w['message'], 'round' => $w['round'], 'proposals' => $proposals, 'feedback' => $w['feedback'], 'chosen' => $w['chosen'], 'canPropose' => StructurePlanner::canPropose($site)];
    }

    /**
     * @param  array{status: string, since: int|null}  $w
     */
    private static function wizardRunning(array $w): bool
    {
        return $w['status'] === 'running' && $w['since'] !== null && $w['since'] > now()->subMinutes(10)->getTimestamp();
    }

    public function addBlock(Request $request, string $site): RedirectResponse
    {
        $request->validate(['page' => ['required', 'string', 'max:60'], 'type' => ['required', 'string', 'max:30']]);
        $this->blocks(fn (Site $s) => $this->editor->addSection($s, $this->orgName(), $request->string('page')->toString(), $request->string('type')->toString()), $site);

        return back();
    }

    public function removeBlock(Request $request, string $site): RedirectResponse
    {
        $request->validate(['page' => ['required', 'string', 'max:60'], 'section' => ['required', 'string', 'max:40']]);
        $this->blocks(fn (Site $s) => $this->editor->removeSection($s, $this->orgName(), $request->string('page')->toString(), $request->string('section')->toString()), $site);

        return back();
    }

    public function moveBlock(Request $request, string $site): RedirectResponse
    {
        $request->validate(['page' => ['required', 'string', 'max:60'], 'section' => ['required', 'string', 'max:40'], 'direction' => ['required', 'in:up,down']]);
        $this->blocks(fn (Site $s) => $this->editor->moveSection($s, $this->orgName(), $request->string('page')->toString(), $request->string('section')->toString(), $request->string('direction')->toString() === 'up' ? -1 : 1), $site);

        return back();
    }

    public function setBlockVariant(Request $request, string $site): RedirectResponse
    {
        $request->validate(['page' => ['required', 'string', 'max:60'], 'section' => ['required', 'string', 'max:40'], 'variant' => ['required', 'integer', 'between:1,3']]);
        $this->blocks(fn (Site $s) => $this->editor->setVariant($s, $this->orgName(), $request->string('page')->toString(), $request->string('section')->toString(), $request->integer('variant')), $site);

        return back();
    }

    public function renamePage(Request $request, string $site): RedirectResponse
    {
        $request->validate(['page' => ['required', 'string', 'max:60'], 'title' => ['required', 'string', 'max:60']]);
        $this->blocks(fn (Site $s) => $this->editor->renamePage($s, $this->orgName(), $request->string('page')->toString(), $request->string('title')->toString()), $site);

        return back();
    }

    /** @param  Closure(Site): void  $change */
    private function blocks(Closure $change, string $site): void
    {
        try {
            $change(Site::query()->findOrFail($site));
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['blocks' => $e->getMessage()]);
        }
    }

    /** Mette le foto non ancora usate nei posti vuoti. */
    public function fillImages(string $site): RedirectResponse
    {
        $model = Site::query()->findOrFail($site);
        $assets = [];
        foreach (SiteAsset::query()->where('site_id', $model->id)->orderBy('created_at')->get() as $a) {
            $assets[] = ['id' => $a->id, 'alt' => (string) $a->alt];
        }
        try {
            $put = $this->editor->fillImageSlots($model, $this->orgName(), $assets);
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        }

        return back()->with('status', $put > 0 ? "Ho messo {$put} foto nei posti vuoti." : 'Non ci sono posti vuoti o foto da abbinare.');
    }

    /** Il logo: si carica come ogni immagine (ridotta, in WebP) e va nell'intestazione; dai suoi colori si propone il colore del sito. */
    public function setLogo(Request $request, string $site): RedirectResponse
    {
        $request->validate(['logo' => ['required', 'file', 'max:8192']]);
        $file = $request->file('logo');
        $raw = $file instanceof UploadedFile ? file_get_contents($file->getRealPath()) : false;
        $model = Site::query()->findOrFail($site);
        try {
            if ($raw === false) {
                throw new SiteError('Non è stato possibile leggere il file.');
            }
            $asset = $this->assets->add($model, $raw, 'Logo');
            $this->editor->setLogo($model, $this->orgName(), $asset->id);
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['logo' => $e->getMessage()]);
        }

        return back();
    }

    public function removeLogo(string $site): RedirectResponse
    {
        $this->editor->setLogo(Site::query()->findOrFail($site), $this->orgName(), null);

        return back();
    }

    public function setWhatsapp(Request $request, string $site): RedirectResponse
    {
        $request->validate(['on' => ['required', 'boolean']]);
        $this->editor->setWhatsapp(Site::query()->findOrFail($site), $this->orgName(), $request->boolean('on'));

        return back();
    }

    /** Accende o spegne le statistiche senza cookie del sito. */
    public function setStats(Request $request, string $site): RedirectResponse
    {
        $request->validate(['on' => ['required', 'boolean'], 'consent' => ['sometimes', 'boolean']]);
        $model = Site::query()->findOrFail($site);
        $model->stats_enabled = $request->boolean('on');
        if ($request->has('consent')) {
            $model->stats_consent = $request->boolean('consent');
        }
        $model->save();

        return back();
    }

    public function unpublish(string $site): RedirectResponse
    {
        $this->publisher->unpublish(Site::query()->findOrFail($site));

        return back();
    }

    /** Riporta in bozza una vecchia versione; per metterla in linea si pubblica di nuovo. */
    public function restore(string $site, string $version): RedirectResponse
    {
        try {
            $this->publisher->restore(Site::query()->findOrFail($site), $version);
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['publish' => $e->getMessage()]);
        }

        return back();
    }

    /** L'anteprima di una pagina: HTML completo in una cornice isolata (niente script, nessuna risorsa esterna). */
    public function preview(Request $request, string $site): PlainResponse
    {
        $page = $request->query('pagina');
        try {
            $html = $this->editor->preview(Site::query()->findOrFail($site), $this->context->require()->id, $this->orgName(), is_string($page) && $page !== '' ? $page : 'home');
        } catch (SiteError $e) {
            abort(404, $e->getMessage());
        }

        return new PlainResponse($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data: https:",
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * I colori del logo (da proporre al cliente); vuoto senza logo.
     *
     * @return list<string>
     */
    private function logoColors(Site $site): array
    {
        $id = $this->editor->logoId($site, $this->orgName());
        $asset = $id !== null ? $this->assets->find($site, $id) : null;
        $bytes = $asset !== null ? $this->assets->bytes($asset) : null;

        return $bytes !== null ? LogoColors::from($bytes) : [];
    }

    /** @return list<array{id: string, alt: string|null, width: int|null, height: int|null, url: string}> */
    private function assetList(Site $site): array
    {
        $out = [];
        foreach (SiteAsset::query()->where('site_id', $site->id)->orderByDesc('created_at')->get() as $a) {
            $out[] = ['id' => $a->id, 'alt' => $a->alt, 'width' => $a->width, 'height' => $a->height, 'url' => '/gestionale/sito/'.$site->id.'/immagini/'.$a->id];
        }

        return $out;
    }

    private function orgName(): string
    {
        return $this->operator->get()->orgName ?? 'La nostra associazione';
    }
}
