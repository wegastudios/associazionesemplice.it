<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteServices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Scheda «Servizi e cookie» di un sito: collegare un servizio chiede la password, spegnerlo no. */
final readonly class SiteServicesController
{
    public function __construct(private SiteServices $services, private CurrentOperator $operator) {}

    public function update(Request $request, string $site, string $code): RedirectResponse
    {
        $request->validate(['params' => ['nullable', 'array'], 'params.*' => ['nullable', 'string', 'max:2100'], 'accepted' => ['nullable', 'integer']]);
        $model = Site::query()->findOrFail($site);
        $params = $request->input('params');
        $accepted = $request->input('accepted');
        try {
            $this->services->enable($model, $code, is_array($params) ? $params : [], is_numeric($accepted) ? (int) $accepted : null, $this->userId());
        } catch (SiteError $e) {
            throw ValidationException::withMessages(['service' => $e->getMessage()]);
        }

        return back();
    }

    public function destroy(string $site, string $code): RedirectResponse
    {
        $this->services->disable(Site::query()->findOrFail($site), $code, $this->userId());

        return back();
    }

    private function userId(): string
    {
        return $this->operator->get()->userId ?? abort(403);
    }
}
