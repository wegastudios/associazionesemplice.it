<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Pwa;

use App\Modules\AreaSoci\Push\WebPushCrypto;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgSettings;

/**
 * App installabile dell'area soci (dal Pwa del plugin): manifest, service worker e pagina «sei offline». Spenta di default, per
 * associazione. Il service worker non salva mai le pagine: i dati personali restano solo in rete; tiene solo la pagina offline,
 * i file di interfaccia (con impronta nel nome) e, in seguito, le notifiche. Tutto sta sotto /area/, quindi non tocca il gestionale.
 */
final readonly class AreaApp
{
    public const ENABLED = 'area.pwa_enabled';

    public const PUSH = 'area.push_enabled';

    public const NAME = 'area.pwa_name';

    public const SHORT_NAME = 'area.pwa_short_name';

    public const SCOPE = '/area/';

    public function __construct(private OrgSettings $settings, private AddOns $addOns) {}

    /** L'associazione ha l'add-on «App dei soci» (e l'interruttore di rilascio è acceso)? Senza, niente app né notifiche, qualunque cosa dica l'impostazione. */
    public function addOn(): bool
    {
        return $this->addOns->enabled(Feature::MemberApp);
    }

    public function enabled(): bool
    {
        return $this->settings->get(self::ENABLED, false) === true && $this->addOn();
    }

    /** Le notifiche push: spente di default, servono l'app accesa e openssl. */
    public function pushEnabled(): bool
    {
        return $this->enabled() && $this->settings->get(self::PUSH, false) === true && WebPushCrypto::supported();
    }

    public function pushSetting(): bool
    {
        return $this->settings->get(self::PUSH, false) === true;
    }

    public function save(bool $enabled, ?string $name, ?string $shortName, bool $push = false): void
    {
        $this->settings->set(self::PUSH, $enabled && $push);
        $this->settings->set(self::ENABLED, $enabled);
        $this->settings->set(self::NAME, $name === null || trim($name) === '' ? null : mb_substr(trim($name), 0, 45));
        $this->settings->set(self::SHORT_NAME, $shortName === null || trim($shortName) === '' ? null : mb_substr(trim($shortName), 0, 12));
    }

    /** Il nome scelto (vuoto se non c'è): per il modulo del gestionale. */
    public function nameSetting(): string
    {
        $n = $this->settings->get(self::NAME);

        return is_string($n) ? $n : '';
    }

    public function shortNameSetting(): string
    {
        $n = $this->settings->get(self::SHORT_NAME);

        return is_string($n) ? $n : '';
    }

    /** Il nome scelto, altrimenti quello dell'associazione. */
    public function name(string $org): string
    {
        $n = $this->settings->get(self::NAME);
        $n = is_string($n) ? trim($n) : '';

        return mb_substr($n !== '' ? $n : $org, 0, 45);
    }

    public function shortName(string $org): string
    {
        $n = $this->settings->get(self::SHORT_NAME);
        $n = is_string($n) ? trim($n) : '';

        return mb_substr($n !== '' ? $n : $this->name($org), 0, 12);
    }

    /** @return array<string, mixed> */
    public function manifest(string $org): array
    {
        return [
            'name' => $this->name($org),
            'short_name' => $this->shortName($org),
            'description' => 'Area soci di '.$this->name($org),
            'lang' => 'it',
            'start_url' => '/area/?source=pwa',
            'scope' => self::SCOPE,
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'theme_color' => '#f5f6fa',
            'icons' => [
                ['src' => '/assets/brand/icona-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/assets/brand/icona-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ],
        ];
    }

    /** Script che toglie un service worker rimasto da quando l'app era accesa. */
    public function removalScript(): string
    {
        return "self.addEventListener('install',function(){self.skipWaiting();});\n"
            ."self.addEventListener('activate',function(e){e.waitUntil(self.registration.unregister().then(function(){return caches.keys();}).then(function(k){return Promise.all(k.filter(function(n){return n.indexOf('area-app-')===0;}).map(function(n){return caches.delete(n);}));}));});\n";
    }

    public function serviceWorker(string $org): string
    {
        $js = <<<'JS'
/* Associazione Semplice — service worker dell'area soci. Le pagine non si salvano mai: i dati personali restano solo in rete. Qui solo offline minimo. */
const CACHE = 'area-app-%VER%';
const OFFLINE = '/area/offline';
const AREA_PATHS = ['/area', '/area/'];
const ASSETS = '/build/assets/';
const NAME = %NAME%;
const ICON = '/assets/brand/icona-192.png';
self.addEventListener('install', function (e) {
	e.waitUntil(caches.open(CACHE).then(function (c) { return c.add(new Request(OFFLINE, { cache: 'reload' })); }).then(function () { return self.skipWaiting(); }));
});
self.addEventListener('activate', function (e) {
	e.waitUntil(caches.keys().then(function (keys) {
		return Promise.all(keys.filter(function (k) { return k !== CACHE && k.indexOf('area-app-') === 0; }).map(function (k) { return caches.delete(k); }));
	}).then(function () { return self.clients.claim(); }));
});
self.addEventListener('fetch', function (e) {
	var req = e.request;
	if (req.method !== 'GET') { return; }
	var url = new URL(req.url);
	if (url.origin !== self.location.origin) { return; }
	if (req.mode === 'navigate') {
		/* solo la tessera: le altre pagine (pagamenti, profilo, gestionale) non passano di qui, né attese né pagina offline */
		if (AREA_PATHS.indexOf(url.pathname) === -1) { return; }
		e.respondWith(fetch(req).catch(function () { return caches.match(OFFLINE); }));
		return;
	}
	if (url.pathname.indexOf(ASSETS) === 0) {
		e.respondWith(caches.open(CACHE).then(function (c) {
			return c.match(req).then(function (hit) {
				if (hit) { return hit; }
				return fetch(req).then(function (r) { if (r && r.ok) { c.put(req, r.clone()); } return r; });
			});
		}));
	}
});
self.addEventListener('push', function (e) {
	var d = {};
	try { d = e.data ? e.data.json() : {}; } catch (err) { d = { body: e.data ? e.data.text() : '' }; }
	e.waitUntil(self.registration.showNotification(d.title || NAME, { body: d.body || '', icon: d.icon || ICON, badge: d.icon || ICON, data: { url: d.url || '/area' } }));
});
self.addEventListener('notificationclick', function (e) {
	e.notification.close();
	var url = self.location.origin + '/area';
	try {
		var u = new URL((e.notification.data && e.notification.data.url) || '/area', self.location.origin);
		/* solo indirizzi dell'area soci: un messaggio non può mandare altrove */
		if (u.origin === self.location.origin && (u.pathname === '/area' || u.pathname.indexOf('/area/') === 0)) { url = u.href; }
	} catch (err) {}
	e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
		for (var i = 0; i < list.length; i++) { if (list[i].url === url && 'focus' in list[i]) { return list[i].focus(); } }
		return self.clients.openWindow(url);
	}));
});
JS;

        return strtr($js, [
            '%VER%' => substr(hash('sha256', $this->name($org).'|2'), 0, 8),
            '%NAME%' => (string) json_encode($this->name($org), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT),
        ]);
    }

    public function offlinePage(string $org): string
    {
        $name = e($this->name($org));

        return '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Sei offline</title></head>'
            .'<body style="font-family:system-ui,sans-serif;margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;text-align:center;padding:24px;color:#1d2327">'
            .'<main><img src="/assets/brand/icona-192.png" alt="" width="72" height="72" style="border-radius:16px;margin:0 auto 16px;display:block"><h1 style="font-size:1.4rem;margin:.2em 0">Sei offline</h1>'
            .'<p style="color:#50575e;max-width:30em">'.$name.' ha bisogno di una connessione per mostrarti i tuoi dati. Appena sei di nuovo online puoi riprovare.</p>'
            .'<button type="button" onclick="location.reload()" style="margin-top:12px;min-height:48px;padding:0 28px;border:0;border-radius:10px;background:#4f46e5;color:#fff;font:inherit;font-weight:600">Riprova</button></main></body></html>';
    }
}
