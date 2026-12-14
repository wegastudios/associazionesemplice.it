/*
 * Consenso ai servizi collegati al sito dell'associazione. La configurazione è nella costante CONFIG, scritta dal
 * generatore. Nessun codice di terzi parte prima del consenso per la sua categoria (le statistiche anonime, senza
 * cookie, partono subito). La scelta sta in un solo cookie tecnico del sito, per 6 mesi: nessun dato esce da qui.
 */
(function () {
    'use strict';
    var CONFIG = __CONFIG__;
    var COOKIE = 'consenso_sito';
    var LABELS = { statistics: 'Statistiche', marketing: 'Marketing', functional: 'Funzionali', media: 'Mappe e video' };
    var started = {};

    function read() {
        var match = document.cookie.match(new RegExp('(?:^|; )' + COOKIE + '=([^;]*)'));
        if (!match) { return null; }
        try {
            var value = JSON.parse(decodeURIComponent(match[1]));
            return value && value.v === CONFIG.version && Array.isArray(value.c) ? value.c : null;
        } catch (e) { return null; }
    }

    function write(categories) {
        var value = encodeURIComponent(JSON.stringify({ v: CONFIG.version, c: categories }));
        document.cookie = COOKIE + '=' + value + '; Max-Age=15552000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
    }

    function script(src, attributes) {
        var node = document.createElement('script');
        node.async = true;
        node.src = src;
        Object.keys(attributes || {}).forEach(function (key) { node.setAttribute(key, attributes[key]); });
        document.head.appendChild(node);
    }

    /* Gli script aggiunti dall'associazione (approvati): prima gli indirizzi esterni, poi il codice, nell'ordine. */
    function module(item) {
        (item.file ? item.sources.concat([item.file]) : item.sources).forEach(function (src) {
            var node = document.createElement('script');
            node.async = false;
            node.src = src;
            document.head.appendChild(node);
        });
    }

    /* Il riquadro di una mappa o di un video, al posto dell'invito a caricarlo. */
    function frame(code, src, title) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-consent-media="' + code + '"]'), function (box) {
            var node = document.createElement('iframe');
            node.src = src;
            node.title = title;
            node.loading = 'lazy';
            node.allowFullscreen = true;
            node.referrerPolicy = 'strict-origin-when-cross-origin';
            box.textContent = '';
            box.className = 'cs-media cs-on';
            box.appendChild(node);
        });
    }

    var LOADERS = {
        google_maps: function (p) { frame('google_maps', p.embed, 'Mappa'); },
        youtube: function (p) { frame('youtube', 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(p.video), 'Video'); },
        vimeo: function (p) { frame('vimeo', 'https://player.vimeo.com/video/' + encodeURIComponent(p.video) + '?dnt=1', 'Video'); },
        ga4: function (p) {
            window.dataLayer = window.dataLayer || [];
            window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
            window.gtag('js', new Date());
            window.gtag('config', p.id);
            script('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(p.id));
        },
        matomo: function (p) {
            var base = 'https://' + p.host + '/';
            window._paq = window._paq || [];
            window._paq.push(['trackPageView'], ['enableLinkTracking'], ['setTrackerUrl', base + 'matomo.php'], ['setSiteId', p.id]);
            script(base + 'matomo.js');
        },
        plausible: function (p) { script('https://plausible.io/js/script.js', { 'data-domain': p.domain }); },
        umami: function (p) { script('https://' + p.host + '/script.js', { 'data-website-id': p.id }); },
        meta_pixel: function (p) {
            if (!window.fbq) {
                var fbq = function () { if (fbq.callMethod) { fbq.callMethod.apply(fbq, arguments); } else { fbq.queue.push(arguments); } };
                fbq.push = fbq; fbq.loaded = true; fbq.version = '2.0'; fbq.queue = [];
                window.fbq = fbq; window._fbq = fbq;
                script('https://connect.facebook.net/en_US/fbevents.js');
            }
            window.fbq('init', p.id);
            window.fbq('track', 'PageView');
        },
        gtm: function (p) {
            window.dataLayer = window.dataLayer || [];
            window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
            script('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(p.id));
        }
    };

    function start(categories) {
        CONFIG.services.forEach(function (service) {
            if (started[service.code] || (service.consent && categories.indexOf(service.category) === -1) || !LOADERS[service.code]) { return; }
            started[service.code] = true;
            LOADERS[service.code](service.params);
        });
        CONFIG.modules.forEach(function (item) {
            if (started[item.code] || (item.consent && categories.indexOf(item.category) === -1)) { return; }
            started[item.code] = true;
            module(item);
        });
    }

    /* Ritirando il consenso si tolgono i cookie che i servizi hanno messo sul nostro dominio e si ricarica la pagina. */
    function forget() {
        var domain = location.hostname.split('.').slice(-2).join('.');
        document.cookie.split('; ').forEach(function (pair) {
            var name = pair.split('=')[0];
            if (!/^(_ga|_gid|_gat|_pk_|_fbp|_gcl)/.test(name)) { return; }
            ['', '; Domain=.' + location.hostname, '; Domain=.' + domain].forEach(function (d) {
                document.cookie = name + '=; Max-Age=0; Path=/' + d;
            });
        });
    }

    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text) { node.textContent = text; }
        return node;
    }

    function button(text, onClick) {
        var node = element('button', 'cs-btn', text);
        node.type = 'button';
        node.addEventListener('click', onClick);
        return node;
    }

    var panel = null;

    function close() { if (panel) { panel.remove(); panel = null; } }

    function choose(categories) {
        var before = read() || [];
        var withdrawn = before.some(function (c) { return categories.indexOf(c) === -1; });
        write(categories);
        close();
        if (withdrawn) { forget(); location.reload(); return; }
        start(categories);
    }

    function show() {
        close();
        var current = read() || [];
        panel = element('section', 'cs-panel');
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', 'Scelta sui cookie e sui servizi di altri');
        panel.appendChild(element('p', 'cs-text', 'Alcune funzioni di questo sito (statistiche o servizi di altri) partono solo se le accetti. Puoi cambiare idea quando vuoi con «Gestisci cookie» in fondo alla pagina.'));
        var link = element('a', '', 'Quali servizi e cookie');
        link.href = '/cookie';
        panel.appendChild(link);
        var boxes = {};
        var list = element('div', 'cs-choices');
        list.hidden = true;
        CONFIG.categories.forEach(function (category) {
            var label = element('label', 'cs-choice');
            var box = document.createElement('input');
            box.type = 'checkbox';
            box.checked = current.indexOf(category) !== -1;
            boxes[category] = box;
            label.appendChild(box);
            label.appendChild(document.createTextNode(' ' + LABELS[category]));
            list.appendChild(label);
        });
        list.appendChild(button('Salva le scelte', function () {
            choose(CONFIG.categories.filter(function (c) { return boxes[c].checked; }));
        }));
        var actions = element('div', 'cs-actions');
        actions.appendChild(button('Accetta tutti', function () { choose(CONFIG.categories.slice()); }));
        actions.appendChild(button('Rifiuta', function () { choose([]); }));
        actions.appendChild(button('Scegli', function () { list.hidden = !list.hidden; }));
        panel.appendChild(actions);
        panel.appendChild(list);
        document.body.appendChild(panel);
    }

    var saved = read();
    start(saved || []);
    if (CONFIG.categories.length) {
        document.addEventListener('click', function (event) {
            if (event.target.closest && event.target.closest('[data-consent-open]')) { event.preventDefault(); show(); }
            if (event.target.closest && event.target.closest('[data-consent-media-load]')) {
                var accepted = read() || [];
                choose(accepted.indexOf('media') === -1 ? accepted.concat(['media']) : accepted);
            }
        });
        if (saved === null) { show(); }
    }
})();
