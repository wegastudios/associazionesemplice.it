<?php

declare(strict_types=1);

namespace App\Modules\Sito\Consent;

/**
 * Il catalogo chiuso dei servizi che un ente può collegare al proprio sito (decisione di Luca, 10/12/2026): ogni voce è un
 * modello fisso con valori validati. Per qualunque altro codice c'è il «modulo personalizzato», che passa dall'approvazione
 * dello staff. Nessun servizio parte senza che l'ente lo accenda; nessuno parte prima del consenso se la categoria lo richiede.
 */
final class ServiceCatalog
{
    private const HOST = '(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}';

    /** @var array<string, ConsentService>|null */
    private static ?array $all = null;

    /** @return array<string, ConsentService> */
    public static function all(): array
    {
        return self::$all ??= self::build();
    }

    public static function find(string $code): ?ConsentService
    {
        return self::all()[$code] ?? null;
    }

    /** @return array<string, ConsentService> */
    private static function build(): array
    {
        $list = [
            new ConsentService('ga4', 'Google Analytics 4', 'Google Ireland Limited', ServiceCategory::Statistics,
                'Statistiche sulle visite al sito (pagine viste, provenienza, dispositivo).',
                'Cookie «_ga» e «_ga_*» (fino a 2 anni) per riconoscere il browser tra una visita e l\'altra.',
                'https://policies.google.com/privacy', true,
                ['www.googletagmanager.com', 'www.google-analytics.com', 'region1.google-analytics.com', 'analytics.google.com'],
                [new ServiceParam('id', 'ID di misurazione (G-…)', 'G-[A-Z0-9]{6,12}')]),
            new ConsentService('matomo', 'Matomo', 'Il titolare dell\'installazione indicata (di norma l\'ente stesso)', ServiceCategory::Statistics,
                'Statistiche sulle visite al sito, su un\'installazione di Matomo scelta dall\'ente.',
                'Cookie «_pk_id» (13 mesi) e «_pk_ses» (30 minuti).',
                'https://matomo.org/privacy-policy/', false,
                [],
                [new ServiceParam('host', 'Indirizzo dell\'installazione (senza https://)', self::HOST), new ServiceParam('id', 'Numero del sito', '[1-9][0-9]{0,8}')],
                'host'),
            new ConsentService('plausible', 'Plausible Analytics', 'Plausible Insights OÜ (Estonia)', ServiceCategory::Anonymous,
                'Statistiche anonime sulle visite al sito, senza cookie né dati personali.',
                'Nessun cookie.',
                'https://plausible.io/data-policy', false,
                ['plausible.io'],
                [new ServiceParam('domain', 'Dominio del sito come registrato su Plausible', self::HOST)]),
            new ConsentService('umami', 'Umami', 'Umami Software, Inc. oppure l\'installazione indicata dall\'ente', ServiceCategory::Anonymous,
                'Statistiche anonime sulle visite al sito, senza cookie.',
                'Nessun cookie.',
                'https://umami.is/privacy', false,
                [],
                [new ServiceParam('host', 'Indirizzo del servizio (senza https://)', self::HOST, 'cloud.umami.is'), new ServiceParam('id', 'ID del sito (formato UUID)', '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}')],
                'host'),
            new ConsentService('meta_pixel', 'Meta Pixel', 'Meta Platforms Ireland Limited', ServiceCategory::Marketing,
                'Misura le visite e le azioni compiute dopo un annuncio, e permette di mostrare annunci mirati.',
                'Cookie «_fbp» (fino a 3 mesi) e identificativi collegati agli account Meta.',
                'https://www.facebook.com/privacy/policy/', true,
                ['connect.facebook.net', 'www.facebook.com'],
                [new ServiceParam('id', 'ID del Pixel (15-16 cifre)', '[0-9]{15,16}')]),
            new ConsentService('gtm', 'Google Tag Manager', 'Google Ireland Limited', ServiceCategory::Marketing,
                'Contenitore che carica altri servizi scelti dall\'ente. Poiché quello che carica non è sotto il nostro controllo, vale come marketing: parte solo dopo il consenso.',
                'Dipende dai servizi caricati dal contenitore (da indicare nell\'informativa dell\'ente).',
                'https://policies.google.com/privacy', true,
                ['www.googletagmanager.com'],
                [new ServiceParam('id', 'ID del contenitore (GTM-…)', 'GTM-[A-Z0-9]{4,10}')]),
            new ConsentService('google_maps', 'Google Maps (mappa incorporata)', 'Google Ireland Limited', ServiceCategory::Media,
                'Mostra una mappa interattiva (per esempio la sede).',
                'Cookie e identificativi di Google caricati dal riquadro della mappa.',
                'https://policies.google.com/privacy', true,
                ['www.google.com'],
                [new ServiceParam('embed', 'Indirizzo di incorporamento della mappa (da Google Maps → Condividi → Incorpora)', 'https://www\.google\.com/maps/embed\?pb=[A-Za-z0-9!%._~:;,=+-]{10,2000}')]),
            new ConsentService('youtube', 'YouTube (video incorporato)', 'Google Ireland Limited', ServiceCategory::Media,
                'Mostra un video di YouTube nella pagina, in modalità a privacy avanzata.',
                'Cookie e identificativi di Google caricati dal lettore, anche in modalità a privacy avanzata.',
                'https://policies.google.com/privacy', true,
                ['www.youtube-nocookie.com'],
                [new ServiceParam('video', 'Codice del video (11 caratteri)', '[A-Za-z0-9_-]{11}')]),
            new ConsentService('vimeo', 'Vimeo (video incorporato)', 'Vimeo.com, Inc.', ServiceCategory::Media,
                'Mostra un video di Vimeo nella pagina.',
                'Cookie e identificativi di Vimeo caricati dal lettore.',
                'https://vimeo.com/privacy', true,
                ['player.vimeo.com'],
                [new ServiceParam('video', 'Numero del video', '[0-9]{4,12}')]),
        ];

        $map = [];
        foreach ($list as $service) {
            $map[$service->code] = $service;
        }

        return $map;
    }
}
