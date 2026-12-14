<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Http\Controllers;

use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Services\NewsletterService;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Newsletter: fornitore, chiavi, lista e stato dell'allineamento con i consensi. */
final readonly class NewsletterController
{
    public function __construct(private NewsletterService $service) {}

    public function index(Request $request): Response
    {
        $providers = [];
        foreach (NewsletterService::providers() as $id => $label) {
            $providers[] = ['id' => $id, 'label' => $label, 'fields' => NewsletterService::fieldsOf($id)];
        }
        $lists = [];
        $listsError = null;
        $settings = $this->service->settingsView();
        if ($settings['provider'] !== null && $request->query('liste') !== null) {
            try {
                foreach ($this->service->lists() as $id => $name) {
                    $lists[] = ['id' => (string) $id, 'name' => $name];
                }
            } catch (BroadcastError $e) {
                $listsError = $e->getMessage();
            }
        }

        return Inertia::render('Comunicazioni/Newsletter', [
            'brevo' => self::brevoLink(), 'settings' => $settings, 'providers' => $providers, 'lists' => $lists, 'listsError' => $listsError,
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    /**
     * Dove aprire un account Brevo: il link affiliato se configurato (config/partner.php, solo https), altrimenti il sito.
     *
     * @return array{url: string, affiliate: bool}
     */
    private static function brevoLink(): array
    {
        $url = config('partner.brevo_url');
        $url = is_string($url) ? trim($url) : '';

        return str_starts_with($url, 'https://') ? ['url' => $url, 'affiliate' => true] : ['url' => 'https://www.brevo.com/', 'affiliate' => false];
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['provider' => ['required', 'string', 'max:20'], 'keys' => ['nullable', 'array'], 'keys.*' => ['nullable', 'string', 'max:300']]));
        $keys = [];
        $raw = $request->input('keys');
        foreach (is_array($raw) ? $raw : [] as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $keys[$k] = $v;
            }
        }
        try {
            $this->service->saveSettings(Input::string($data, 'provider'), $keys);
        } catch (BroadcastError $e) {
            return back()->withErrors(['newsletter' => $e->getMessage()]);
        }

        return to_route('comunicazioni.newsletter', ['liste' => 1])->with('status', 'Impostazioni della newsletter salvate: ora scegli la lista.');
    }

    /** Toglie fornitore, lista e chiavi della newsletter: da noi non resta nulla. */
    public function clear(): RedirectResponse
    {
        $this->service->clearSettings();

        return back()->with('status', 'Chiavi della newsletter tolte: da noi non ne resta nessuna.');
    }

    public function list(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['list' => ['required', 'string', 'max:100']]));
        try {
            $this->service->chooseList(Input::string($data, 'list'));
        } catch (BroadcastError $e) {
            return back()->withErrors(['newsletter' => $e->getMessage()]);
        }

        return to_route('comunicazioni.newsletter')->with('status', 'Lista scelta: le persone con il consenso entrano nella lista questa notte.');
    }

    public function check(): RedirectResponse
    {
        $r = $this->service->check();

        return back()->with('status', $r['message']);
    }
}
