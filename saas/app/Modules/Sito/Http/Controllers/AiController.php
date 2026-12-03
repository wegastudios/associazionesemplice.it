<?php

declare(strict_types=1);

namespace App\Modules\Sito\Http\Controllers;

use App\Modules\Core\Contracts\Input;
use App\Modules\Sito\Services\ByokSettings;
use App\Modules\Sito\Services\SiteError;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** AI con la propria chiave: scelta del fornitore e del modello, chiave (mai restituita), prova di collegamento. */
final readonly class AiController
{
    public function __construct(private ByokSettings $settings) {}

    public function index(): Response
    {
        return Inertia::render('Sito/Ai', ['settings' => $this->settings->view(), 'providers' => $this->settings->providers()]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'provider' => ['required', 'string', 'max:20'],
            'model' => ['required', 'string', 'max:80'],
            'api_key' => ['nullable', 'string', 'max:300'],
        ]));
        try {
            $this->settings->save(Input::string($data, 'provider'), Input::string($data, 'model'), Input::optionalString($data, 'api_key') ?? '');
        } catch (SiteError $e) {
            return back()->withErrors(['ai' => $e->getMessage()]);
        }

        return back()->with('status', 'Impostazioni salvate.');
    }

    public function check(): RedirectResponse
    {
        $r = $this->settings->check();

        return back()->with('status', $r['ok'] ? $r['message'] : 'Collegamento non riuscito: '.$r['message']);
    }

    public function clear(): RedirectResponse
    {
        $this->settings->clear();

        return back()->with('status', 'Chiave rimossa.');
    }
}
