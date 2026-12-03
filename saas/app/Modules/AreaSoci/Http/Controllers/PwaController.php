<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Push\MemberPush;
use App\Modules\AreaSoci\Push\WebPushCrypto;
use App\Modules\AreaSoci\Pwa\AreaApp;
use App\Modules\AreaSoci\Wallet\MemberWallet;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/** App installabile dell'area soci: i tre file (manifest, service worker, pagina offline) e l'interruttore del gestionale. */
final readonly class PwaController
{
    public function __construct(private AreaApp $app, private MemberPush $push, private MemberWallet $wallet) {}

    public function manifest(Request $request): Response
    {
        if (! $this->app->enabled()) {
            abort(404);
        }

        return $this->file($request, (string) json_encode($this->app->manifest($this->org($request)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'application/manifest+json; charset=utf-8');
    }

    /** Spenta l'app, il file toglie il service worker rimasto nei dispositivi. */
    public function worker(Request $request): Response
    {
        $js = $this->app->enabled() ? $this->app->serviceWorker($this->org($request)) : $this->app->removalScript();

        return $this->file($request, $js, 'application/javascript; charset=utf-8', ['Service-Worker-Allowed' => AreaApp::SCOPE]);
    }

    public function offline(Request $request): Response
    {
        if (! $this->app->enabled()) {
            abort(404);
        }

        return $this->file($request, $this->app->offlinePage($this->org($request)), 'text/html; charset=utf-8');
    }

    /** Dal gestionale (add-on «App dei soci»): la pagina con l'interruttore, il nome e le notifiche. */
    public function show(): InertiaResponse
    {
        return Inertia::render('AreaSoci/AppDeiSoci', [
            'app' => ['enabled' => $this->app->enabled(), 'push' => $this->app->pushSetting(), 'name' => $this->app->nameSetting(), 'short_name' => $this->app->shortNameSetting(), 'push_supported' => WebPushCrypto::supported()],
            'wallet' => $this->wallet->status(),
        ]);
    }

    /** Dal gestionale: accende o spegne l'app e ne sceglie il nome. */
    public function update(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['enabled' => ['boolean'], 'push' => ['boolean'], 'name' => ['nullable', 'string', 'max:45'], 'short_name' => ['nullable', 'string', 'max:12']]));
        $this->app->save(Input::bool($data, 'enabled', false), Input::optionalString($data, 'name'), Input::optionalString($data, 'short_name'), Input::bool($data, 'push', false));

        return back()->with('status', 'App dei soci salvata.');
    }

    /** Nuove chiavi per le notifiche: i dispositivi attivi smettono di riceverle e i soci le riattivano. Chiede la password. */
    public function resetKeys(): RedirectResponse
    {
        $this->push->resetKeys();

        return back()->with('status', 'Chiavi delle notifiche rifatte: i soci devono riattivare le notifiche sul loro telefono.');
    }

    private function org(Request $request): string
    {
        $org = $request->attributes->get('member_org');

        return is_array($org) && is_string($org['name'] ?? null) ? $org['name'] : '';
    }

    /** @param  array<string, string>  $headers */
    private function file(Request $request, string $body, string $type, array $headers = []): Response
    {
        $response = new Response($body, 200, ['Content-Type' => $type, 'Cache-Control' => 'no-cache', 'X-Content-Type-Options' => 'nosniff'] + $headers);
        $response->setEtag(hash('sha256', $body));
        $response->isNotModified($request);

        return $response;
    }
}
