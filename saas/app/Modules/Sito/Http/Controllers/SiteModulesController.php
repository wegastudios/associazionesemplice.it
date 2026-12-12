<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteModules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Scheda «Script personalizzati» di un sito: inviare e riaccendere chiedono la password, ritirare e spegnere no. */
final readonly class SiteModulesController
{
    public function __construct(private SiteModules $modules, private CurrentOperator $operator) {}

    public function store(Request $request, string $site): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:80'], 'category' => ['required', 'string', 'max:20'],
            'code' => ['nullable', 'string', 'max:'.SiteModules::MAX_BYTES],
            'sources' => ['nullable', 'array', 'max:5'], 'sources.*' => ['nullable', 'string', 'max:600'],
            'hosts' => ['nullable', 'array', 'max:10'], 'hosts.*' => ['nullable', 'string', 'max:255'],
            'accepted' => ['nullable', 'integer'], 'replaces' => ['nullable', 'uuid'],
        ]);
        $model = Site::query()->findOrFail($site);
        $sources = $request->input('sources');
        $hosts = $request->input('hosts');
        $accepted = $request->input('accepted');
        $replaces = $request->input('replaces');
        try {
            $this->modules->submit(
                $model->org_id, $model->id, $request->string('name')->toString(), $request->string('category')->toString(), $request->string('code')->toString(),
                is_array($sources) ? $sources : [], is_array($hosts) ? $hosts : [], is_numeric($accepted) ? (int) $accepted : null, $this->userId(), is_string($replaces) ? $replaces : null,
            );
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['module' => $e->getMessage()]);
        }

        return back();
    }

    public function withdraw(string $site, string $module): RedirectResponse
    {
        $this->modules->withdraw(Site::query()->findOrFail($site)->org_id, $module, $this->userId());

        return back();
    }

    public function on(string $site, string $module): RedirectResponse
    {
        $this->modules->setActive(Site::query()->findOrFail($site)->org_id, $module, true, $this->userId());

        return back();
    }

    public function off(string $site, string $module): RedirectResponse
    {
        $this->modules->setActive(Site::query()->findOrFail($site)->org_id, $module, false, $this->userId());

        return back();
    }

    private function userId(): string
    {
        return $this->operator->get()->userId ?? abort(403);
    }
}
