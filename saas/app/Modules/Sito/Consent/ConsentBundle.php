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

    /** @param  array<string, array<string, string>>  $active  codice => valori già controllati (SiteServices::active) */
    public function __construct(array $active = [])
    {
        $items = [];
        foreach ($active as $code => $params) {
            $service = ServiceCatalog::find($code);
            // Mappe e video si mostrano dentro una sezione della pagina: finché non c'è, non si caricano e non si citano.
            if ($service !== null && $service->category !== ServiceCategory::Media && $service->check($params)['errors'] === []) {
                $items[] = ['service' => $service, 'params' => $params];
            }
        }
        $this->items = $items;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /** @return list<string> le categorie che chiedono il consenso, senza ripetizioni */
    public function categories(): array
    {
        $categories = [];
        foreach ($this->items as $item) {
            if ($item['service']->category->requiresConsent()) {
                $categories[$item['service']->category->value] = true;
            }
        }

        return array_keys($categories);
    }

    public function needsBanner(): bool
    {
        return $this->categories() !== [];
    }

    /** @return array<string, string> file da aggiungere al sito generato */
    public function files(): array
    {
        if ($this->isEmpty()) {
            return [];
        }
        $services = [];
        foreach ($this->items as $item) {
            $category = $item['service']->category;
            $services[] = ['code' => $item['service']->code, 'category' => $category->value, 'consent' => $category->requiresConsent(), 'params' => $item['params']];
        }
        // La versione cambia con i servizi o i valori: allora il banner richiede di nuovo la scelta.
        $config = ['version' => substr(hash('sha256', (string) json_encode($services)), 0, 12), 'categories' => $this->categories(), 'services' => $services];
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

        return [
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
        foreach ($this->items as $item) {
            foreach ($item['service']->hostsFor($item['params']) as $host) {
                $hosts['https://'.$host] = true;
            }
        }
        $list = implode(' ', array_keys($hosts));
        $policy = str_replace("script-src 'none'", "script-src 'self' ".$list, $base);
        $policy = str_replace("img-src 'self' data:", "img-src 'self' data: ".$list, $policy);

        return $policy."; connect-src 'self' ".$list;
    }

    /** Il paragrafo «Cookie e servizi di altri» dell'informativa. */
    public function privacyHtml(): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = '<p>Questo sito usa i servizi indicati qui sotto, scelti dall\'associazione, che ne è titolare del trattamento.'
            .($this->needsBanner() ? ' Quelli che usano cookie o identificativi partono solo se li accetti: la base giuridica è il tuo consenso (art. 6, par. 1, lett. a), che puoi ritirare quando vuoi con «Gestisci cookie».' : ' Non usano cookie né dati che identificano chi visita: base giuridica il legittimo interesse a conoscere l\'uso del sito.')
            .' I dettagli sono nella pagina <a href="/cookie">Cookie e servizi</a>.</p><ul>';
        foreach ($this->items as $item) {
            $s = $item['service'];
            $out .= '<li><strong>'.$e($s->name).'</strong> ('.$e($s->vendor).'): '.$e($s->purpose)
                .($s->outsideEu ? ' I dati possono essere trattati anche fuori dall\'Unione europea.' : '')
                .' <a href="'.$e($s->privacyUrl).'" rel="noopener">Informativa del fornitore</a>.</li>';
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
        foreach ($this->items as $item) {
            $s = $item['service'];
            $out .= '<h2>'.$e($s->name).'</h2><p>'.$e($s->category->label()).' · '.$e($s->vendor).'</p><p>'.$e($s->purpose).'</p><p>'.$e($s->cookies).'</p>'
                .'<p><a href="'.$e($s->privacyUrl).'" rel="noopener">Informativa del fornitore</a></p>';
        }

        return $out.'</div></article>';
    }
}
