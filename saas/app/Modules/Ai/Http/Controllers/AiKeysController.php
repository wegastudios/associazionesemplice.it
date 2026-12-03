<?php

declare(strict_types=1);

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Services\AiKeys;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** AI con la propria chiave: scelta del fornitore e del modello, chiave (mai restituita), prova di collegamento. */
final readonly class AiKeysController
{
    public function __construct(private AiKeys $settings) {}

    public function index(): Response
    {
        return Inertia::render('Ai/Chiavi', ['settings' => $this->settings->view(), 'providers' => $this->settings->providers()]);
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
        } catch (AiError $e) {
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
