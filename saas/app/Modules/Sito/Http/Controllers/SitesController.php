<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteEditor;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PlainResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Siti dell'associazione nel gestionale: elenco e creazione, editor dei testi con anteprima. */
final readonly class SitesController
{
    public function __construct(
        private SiteService $sites,
        private SiteEditor $editor,
        private CurrentOperator $operator,
        private OrgContext $context,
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
            'site' => ['id' => $model->id, 'label' => $model->label, 'subdomain' => $model->subdomain, 'status' => $model->status],
            'pages' => $this->editor->editable($spec),
        ]);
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
            'X-Frame-Options' => 'SAMEORIGIN',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function orgName(): string
    {
        return $this->operator->get()?->orgName ?? 'La nostra associazione';
    }
}
