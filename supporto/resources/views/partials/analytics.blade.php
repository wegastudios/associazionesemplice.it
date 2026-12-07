@php
    $gaId = (string) config('support.analytics.id');
    $nonce = \App\Support\Analytics::nonce(request());
    $gaTitle = \App\Support\Analytics::title(request());
    $gaConfig = array_filter([
        'page_location' => \App\Support\Analytics::location(request()),
        'page_title' => $gaTitle,
        'allow_google_signals' => false,
        'allow_ad_personalization_signals' => false,
    ], fn ($v) => $v !== null);
@endphp
<style>
    .cc { position: fixed; left: 12px; right: 12px; bottom: 12px; z-index: 50; max-width: 44rem; margin: 0 auto; background: var(--card); color: var(--ink); border: 1px solid var(--line); border-radius: var(--r-card); box-shadow: 0 6px 24px rgba(24,26,46,.18); padding: 14px 16px; }
    .cc[hidden] { display: none; }
    .cc-text { margin: 0 0 10px; font-size: .95rem; }
    .cc-prefs { margin: 0 0 10px; }
    .cc-prefs label { display: block; margin: 4px 0; }
    .cc-actions { display: flex; flex-wrap: wrap; gap: 8px; }
    .cc-actions button { min-height: var(--tap); padding: 0 16px; border-radius: var(--r-control); border: 1px solid var(--brand); background: var(--card); color: var(--brand); font: inherit; font-weight: 600; cursor: pointer; }
</style>
<div class="cc" id="cc" role="dialog" aria-label="Cookie" aria-live="polite" hidden>
    <p class="cc-text">Usiamo cookie statistici, solo con il tuo consenso, per capire come viene usato il supporto. Quelli necessari funzionano sempre. <a href="{{ config('support.sso.portal') }}/cookie">Informativa sui cookie</a></p>
    <div class="cc-prefs" hidden>
        <label><input type="checkbox" checked disabled> Necessari (sempre attivi)</label>
        <label><input type="checkbox" data-cc-pref="analytics"> Statistiche</label>
    </div>
    <div class="cc-actions">
        <button type="button" data-cc="reject">Rifiuta</button>
        <button type="button" data-cc="custom">Personalizza</button>
        <button type="button" data-cc="all">Accetta tutti</button>
    </div>
</div>
<script nonce="{{ $nonce }}">
(function () {
    var NAME = 'asem_cc', REV = {{ (int) config('support.analytics.rev') }}, GA = @json($gaId);
    var CONFIG = @json($gaConfig), EVENTS = @json(\App\Support\Analytics::events(request()));
    var cc = document.getElementById('cc');
    var started = false;
    function read() {
        var m = document.cookie.match(new RegExp('(?:^|; )' + NAME + '=([^;]*)'));
        if (!m) { return null; }
        try { return JSON.parse(decodeURIComponent(m[1])); } catch (e) { return null; }
    }
    function write(prefs) {
        var d = new Date(); d.setMonth(d.getMonth() + 6);
        var secure = location.protocol === 'https:' ? '; Secure' : '';
        var shared = /(^|\.)associazionesemplice\.it$/.test(location.hostname);
        // Prima si cancella la copia per host (senza domain), poi si scrive quella condivisa: due cookie renderebbero la lettura ambigua.
        document.cookie = NAME + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/; SameSite=Lax' + secure;
        document.cookie = NAME + '=' + encodeURIComponent(JSON.stringify(prefs)) + '; expires=' + d.toUTCString() + '; path=/; SameSite=Lax' + secure + (shared ? '; domain=.associazionesemplice.it' : '');
    }
    function start() {
        if (started) { return; }
        started = true;
        window.dataLayer = window.dataLayer || [];
        window.gtag = function () { window.dataLayer.push(arguments); };
        var s = document.createElement('script');
        s.async = true;
        s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(GA);
        document.head.appendChild(s);
        window.gtag('js', new Date());
        window.gtag('config', GA, CONFIG);
        EVENTS.forEach(function (e) { window.gtag('event', e.name, e.params || {}); });
    }
    function show() {
        var cur = read() || {};
        cc.querySelectorAll('[data-cc-pref]').forEach(function (i) { i.checked = !!cur[i.getAttribute('data-cc-pref')]; });
        cc.hidden = false;
    }
    function choose(analytics) {
        var before = read();
        var prefs = (before && before.rev === REV) ? before : {};
        prefs.rev = REV;
        prefs.analytics = !!analytics;
        write(prefs); // le altre categorie scelte sul portale (es. marketing) restano
        cc.hidden = true;
        if (before && before.analytics && !analytics) { location.reload(); } else if (analytics) { start(); }
    }
    var saved = read();
    if (saved && saved.rev === REV && saved.analytics) { start(); }
    if (!saved || saved.rev !== REV) { show(); }
    cc.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-cc]');
        if (!b) { return; }
        var a = b.getAttribute('data-cc');
        if (a === 'custom') {
            var box = cc.querySelector('.cc-prefs');
            if (box.hidden) { box.hidden = false; b.textContent = 'Salva la scelta'; return; }
            choose(cc.querySelector('[data-cc-pref="analytics"]').checked);
        } else {
            choose(a === 'all');
        }
    });
    document.querySelectorAll('[data-cc-open]').forEach(function (a) {
        a.addEventListener('click', function (ev) { ev.preventDefault(); show(); });
    });
})();
</script>
