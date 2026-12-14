<?php

declare(strict_types=1);

namespace App\Modules\Sito\Consent;

/**
 * Ciò che i servizi accesi aggiungono al sito generato: lo script del consenso con la sua configurazione, la pagina
 * «Cookie», il testo nell'informativa e gli host che la politica di sicurezza deve aprire. Senza servizi: niente di tutto
 * questo, il sito resta senza script.
 */
final readonly class ConsentBundle
{
    /** @var list<array{service: ConsentService, params: array<string, string>}> */
    private array $items;

    /** @var list<array{name: string, category: ServiceCategory, code: string, sources: list<string>, hosts: list<string>, hash: string}> */
    private array $modules;

    /**
     * @param  array<string, array<string, string>>  $active  codice => valori già controllati (SiteServices::active)
     * @param  bool  $ownStats  l'ente chiede il consenso anche per le statistiche senza cookie del sito
     * @param  list<array{name: string, category: string, code: string, sources: list<string>, hosts: list<string>, hash: string}>  $modules  moduli script approvati e accesi (SiteModules::active)
     */
    public function __construct(array $active = [], public bool $ownStats = false, array $modules = [])
    {
        $approved = [];
        foreach ($modules as $module) {
            $category = ServiceCategory::tryFrom($module['category']);
            if ($category !== null) {
                $approved[] = ['name' => $module['name'], 'category' => $category, 'code' => $module['code'], 'sources' => $module['sources'], 'hosts' => $module['hosts'], 'hash' => $module['hash']];
            }
        }
        $this->modules = $approved;
        $items = [];
        foreach ($active as $code => $params) {
            $service = ServiceCatalog::find($code);
            if ($service !== null && $service->check($params)['errors'] === []) {
                $items[] = ['service' => $service, 'params' => $params];
            }
        }
        $this->items = $items;
    }

    public function isEmpty(): bool
    {
        return $this->items === [] && $this->modules === [] && ! $this->ownStats;
    }

    /** @return list<string> le categorie che chiedono il consenso, senza ripetizioni */
    public function categories(): array
    {
        $categories = $this->ownStats ? [ServiceCategory::Statistics->value => true] : [];
        foreach ($this->items as $item) {
            if ($item['service']->category->requiresConsent()) {
                $categories[$item['service']->category->value] = true;
            }
        }

        foreach ($this->modules as $module) {
            if ($module['category']->requiresConsent()) {
                $categories[$module['category']->value] = true;
            }
        }

        return array_keys($categories);
    }

    public function needsBanner(): bool
    {
        return $this->categories() !== [];
    }

    /** @return list<array{code: string, category: string, consent: bool, params: array<string, string>}> */
    private function services(): array
    {
        $services = [];
        foreach ($this->items as $item) {
            $category = $item['service']->category;
            $services[] = ['code' => $item['service']->code, 'category' => $category->value, 'consent' => $category->requiresConsent(), 'params' => $item['params']];
        }

        return $services;
    }

    /** @return list<array{code: string, category: string, consent: bool, sources: list<string>, file: string|null}> */
    private function scripts(): array
    {
        $scripts = [];
        foreach ($this->modules as $module) {
            $scripts[] = [
                'code' => $module['hash'], 'category' => $module['category']->value, 'consent' => $module['category']->requiresConsent(),
                'sources' => $module['sources'], 'file' => $module['code'] === '' ? null : '/'.self::moduleFile($module['hash']),
            ];
        }

        return $scripts;
    }

    private static function moduleFile(string $hash): string
    {
        return 'assets/moduli/'.substr($hash, 0, 16).'.js';
    }

    /** La versione cambia con i servizi o i valori: allora il banner richiede di nuovo la scelta. */
    public function version(): string
    {
        return substr(hash('sha256', (string) json_encode([$this->services(), $this->ownStats, $this->scripts()])), 0, 12);
    }

    /** Il valore del cookie di scelta (già decodificato) accetta la categoria, per la versione di adesso. */
    public function allows(mixed $cookie, ServiceCategory $category): bool
    {
        $value = is_string($cookie) ? json_decode($cookie, true) : null;

        return is_array($value) && ($value['v'] ?? null) === $this->version() && is_array($value['c'] ?? null) && in_array($category->value, $value['c'], true);
    }

    /** @return array<string, string> file da aggiungere al sito generato */
    public function files(): array
    {
        if ($this->isEmpty()) {
            return [];
        }
        $services = $this->services();
        $config = ['version' => $this->version(), 'categories' => $this->categories(), 'services' => $services, 'modules' => $this->scripts()];
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

        $files = [];
        foreach ($this->modules as $module) {
            if ($module['code'] !== '') {
                $files[self::moduleFile($module['hash'])] = $module['code'];
            }
        }

        return $files + [
            'assets/consenso.js' => str_replace('__CONFIG__', json_encode($config, $flags), (string) file_get_contents(__DIR__.'/consenso.js')),
            'assets/consenso.css' => (string) file_get_contents(__DIR__.'/consenso.css'),
        ];
    }

    /**
     * La politica di sicurezza delle pagine: con nessun servizio resta quella di base; altrimenti apre lo script nostro e
     * i soli host dei servizi accesi.
     */
    public function contentSecurityPolicy(string $base): string
    {
        if ($this->isEmpty()) {
            return $base;
        }
        $hosts = [];
        $frames = [];
        foreach ($this->items as $item) {
            foreach ($item['service']->hostsFor($item['params']) as $host) {
                // Mappe e video sono riquadri: il loro host si apre solo per i riquadri, mai per gli script.
                if ($item['service']->category === ServiceCategory::Media) {
                    $frames['https://'.$host] = true;
                } else {
                    $hosts['https://'.$host] = true;
                }
            }
        }
        foreach ($this->modules as $module) {
            foreach ($module['hosts'] as $host) {
                $hosts['https://'.$host] = true;
            }
        }
        $list = $hosts === [] ? '' : ' '.implode(' ', array_keys($hosts));
        $policy = str_replace("script-src 'none'", "script-src 'self'".$list, $base);
        $policy = str_replace("img-src 'self' data:", "img-src 'self' data:".$list, $policy);

        return $policy."; connect-src 'self'".$list.($frames === [] ? '' : '; frame-src '.implode(' ', array_keys($frames)));
    }

    /**
     * I riquadri delle mappe (`map`) o dei video (`video`): al posto del contenuto c'è un invito a caricarlo, che vale come
     * consenso alla categoria «Mappe e video».
     *
     * @param  'map'|'video'  $kind
     */
    public function mediaHtml(string $kind): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = '';
        foreach ($this->items as $item) {
            $s = $item['service'];
            if ($s->category !== ServiceCategory::Media || ($s->code === 'google_maps') !== ($kind === 'map')) {
                continue;
            }
            $title = $kind === 'map' ? 'Mappa' : 'Video';
            $out .= '<section class="section"><div class="wrap"><h2>'.$title.'</h2><div class="cs-media" data-consent-media="'.$e($s->code).'">'
                .'<p>Il contenuto è di '.$e($s->vendor).' e si carica solo se lo accetti. <a href="/cookie">Cookie e servizi</a></p>'
                .'<button type="button" class="cs-btn" data-consent-media-load>'.($kind === 'map' ? 'Mostra la mappa' : 'Mostra il video').'</button></div></div></section>';
        }

        return $out;
    }

    /** Il paragrafo «Cookie e servizi di altri» dell'informativa. */
    public function privacyHtml(): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($this->items === [] && $this->modules === []) {
            return '<p>Il sito non carica servizi di altri. Salva un cookie tecnico (6 mesi) per ricordare la tua scelta: le statistiche partono solo se le accetti, e puoi cambiare idea con «Gestisci cookie». Dettagli nella pagina <a href="/cookie">Cookie e servizi</a>.</p>';
        }
        $out = '<p>Questo sito usa i servizi indicati qui sotto, scelti dall\'associazione, che ne è titolare del trattamento.'
            .($this->needsBanner() ? ' Quelli che usano cookie o identificativi partono solo se li accetti: la base giuridica è il tuo consenso (art. 6, par. 1, lett. a), che puoi ritirare quando vuoi con «Gestisci cookie».' : ($this->modules === [] ? ' Non usano cookie né dati che identificano chi visita: base giuridica il legittimo interesse a conoscere l\'uso del sito.' : ' Sono indicati dall\'associazione come necessari al funzionamento del sito o come statistiche anonime.'))
            .' I dettagli sono nella pagina <a href="/cookie">Cookie e servizi</a>.</p><ul>';
        foreach ($this->items as $item) {
            $s = $item['service'];
            $out .= '<li><strong>'.$e($s->name).'</strong> ('.$e($s->vendor).'): '.$e($s->purpose)
                .($s->outsideEu ? ' I dati possono essere trattati anche fuori dall\'Unione europea.' : '')
                .' <a href="'.$e($s->privacyUrl).'" rel="noopener">Informativa del fornitore</a>.</li>';
        }

        foreach ($this->modules as $module) {
            $out .= '<li><strong>'.$e($module['name']).'</strong> ('.$e($module['category']->label()).'): script aggiunto dall\'associazione.'
                .($module['hosts'] === [] ? '' : ' Si collega a: '.$e(implode(', ', $module['hosts'])).'.').'</li>';
        }

        return $out.'</ul>';
    }

    /** Il corpo della pagina «Cookie e servizi». */
    public function cookiePageHtml(): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = '<article class="section"><div class="wrap"><h1>Cookie e servizi di altri</h1>';
        if ($this->needsBanner()) {
            $out .= '<p>Il sito salva un solo cookie tecnico («consenso_sito», 6 mesi) per ricordare la tua scelta. Gli altri cookie arrivano solo se accetti il servizio. <button type="button" class="cs-link" data-consent-open>Gestisci cookie</button></p>';
        } else {
            $out .= '<p>Il sito non usa cookie.</p>';
        }
        if ($this->ownStats) {
            $out .= '<h2>Statistiche del sito</h2><p>Contiamo quante volte è aperta ogni pagina, senza cookie e senza dati che identificano chi visita. Il conteggio parte solo se accetti le statistiche.</p>';
        }
        foreach ($this->items as $item) {
            $s = $item['service'];
            $out .= '<h2>'.$e($s->name).'</h2><p>'.$e($s->category->label()).' · '.$e($s->vendor).'</p><p>'.$e($s->purpose).'</p><p>'.$e($s->cookies).'</p>'
                .'<p><a href="'.$e($s->privacyUrl).'" rel="noopener">Informativa del fornitore</a></p>';
        }

        foreach ($this->modules as $module) {
            $out .= '<h2>'.$e($module['name']).'</h2><p>'.$e($module['category']->label()).' · script aggiunto dall\'associazione</p>'
                .($module['hosts'] === [] ? '<p>Non si collega ad altri siti.</p>' : '<p>Si collega a: '.$e(implode(', ', $module['hosts'])).'.</p>');
        }

        return $out.'</div></article>';
    }
}
