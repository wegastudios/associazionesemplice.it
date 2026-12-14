<?php

declare(strict_types=1);

use App\Modules\Sito\Consent\ConsentBundle;
use App\Modules\Sito\Consent\ServiceCategory;
use App\Modules\Sito\Generator\SiteGenerator;
use App\Modules\Sito\Generator\SiteIdentity;

$base = "default-src 'self'; script-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'none'";

it('senza servizi non aggiunge niente: nessuno script, nessuna pagina, politica invariata', function () use ($base): void {
    $bundle = new ConsentBundle;
    $files = (new SiteGenerator(null, null, null, false, $bundle))->generate(sitoSpec(), new SiteIdentity('Circolo'));

    expect($bundle->files())->toBe([])
        ->and($bundle->contentSecurityPolicy($base))->toBe($base)
        ->and($files)->not->toHaveKey('cookie/index.html')
        ->and(implode('', $files))->not->toContain('<script src')->not->toContain('consenso');
});

it('con un servizio che traccia: banner, pagina cookie, informativa e politica solo per i suoi host', function () use ($base): void {
    $bundle = new ConsentBundle(['ga4' => ['id' => 'G-ABC123XYZ9']]);
    $files = (new SiteGenerator(null, null, null, false, $bundle))->generate(sitoSpec(), new SiteIdentity('Circolo'));
    $pages = implode('', array_filter($files, static fn (string $k): bool => str_ends_with($k, '.html'), ARRAY_FILTER_USE_KEY));
    $policy = $bundle->contentSecurityPolicy($base);

    // Nelle pagine c'è solo il nostro script: gli indirizzi di Google li apre lo script dopo il consenso.
    expect($pages)->toContain('src="assets/consenso.js"')->not->toContain('googletagmanager.com')->not->toContain('G-ABC123XYZ9')
        ->and($files['assets/consenso.js'])->toContain('G-ABC123XYZ9')->toContain('"categories":["statistics"]')->not->toContain('__CONFIG__')
        ->and($files['privacy/index.html'])->toContain('Google Analytics 4')->toContain('art. 6, par. 1, lett. a')->not->toContain('non usa cookie')
        ->and($files['cookie/index.html'])->toContain('consenso_sito')->toContain('_ga')
        ->and($files['index.html'])->toContain('data-consent-open')
        ->and($policy)->toContain("script-src 'self' https://www.googletagmanager.com")->toContain("connect-src 'self' https://")->toContain("form-action 'none'")
        ->not->toContain('facebook')->not->toContain('unsafe');
});

it('le sole statistiche anonime non chiedono consenso', function (): void {
    $bundle = new ConsentBundle(['plausible' => ['domain' => 'circolo.example.org']]);
    $files = (new SiteGenerator(null, null, null, false, $bundle))->generate(sitoSpec(), new SiteIdentity('Circolo'));

    expect($bundle->needsBanner())->toBeFalse()
        ->and($files['assets/consenso.js'])->toContain('"consent":false')->toContain('"categories":[]')
        ->and($files['index.html'])->not->toContain('data-consent-open')
        ->and($files['privacy/index.html'])->toContain('Non usano cookie')
        ->and($files['cookie/index.html'])->toContain('Il sito non usa cookie');
});

it('ignora valori non validi e codici sconosciuti', function (): void {
    $bundle = new ConsentBundle(['ga4' => ['id' => '"></script>'], 'altro' => [], 'youtube' => ['video' => 'corto']]);

    expect($bundle->isEmpty())->toBeTrue();
});

it('il consenso chiesto per le statistiche nostre fa comparire il banner e riconosce la scelta', function () use ($base): void {
    $bundle = new ConsentBundle([], true);
    $files = (new SiteGenerator(null, null, null, true, $bundle))->generate(sitoSpec(), new SiteIdentity('Circolo'));

    expect($bundle->needsBanner())->toBeTrue()
        ->and($bundle->categories())->toBe(['statistics'])
        ->and($bundle->contentSecurityPolicy($base))->toContain("script-src 'self';")->toContain("connect-src 'self'")
        ->and($files['index.html'])->toContain('data-consent-open')
        ->and($files['privacy/index.html'])->toContain('il conteggio parte solo se lo accetti')->not->toContain('non usa cookie')
        ->and($files['cookie/index.html'])->toContain('Statistiche del sito');

    $accept = (string) json_encode(['v' => $bundle->version(), 'c' => ['statistics']]);
    expect($bundle->allows($accept, ServiceCategory::Statistics))->toBeTrue()
        ->and($bundle->allows($accept, ServiceCategory::Marketing))->toBeFalse()
        ->and($bundle->allows((string) json_encode(['v' => 'vecchia', 'c' => ['statistics']]), ServiceCategory::Statistics))->toBeFalse()
        ->and($bundle->allows(null, ServiceCategory::Statistics))->toBeFalse()
        ->and($bundle->allows('non json', ServiceCategory::Statistics))->toBeFalse();
});

it('un modulo script approvato parte dopo il consenso, da un file nostro, con i soli host dichiarati', function () use ($base): void {
    $module = ['name' => 'Chat <prova>', 'category' => 'marketing', 'code' => 'window.chat = 1;', 'sources' => ['https://cdn.example.org/chat.js'], 'hosts' => ['cdn.example.org', 'api.example.org'], 'hash' => str_repeat('a', 64)];
    $bundle = new ConsentBundle([], false, [$module]);
    $files = (new SiteGenerator(null, null, null, false, $bundle))->generate(sitoSpec(), new SiteIdentity('Circolo'));

    expect($bundle->categories())->toBe(['marketing'])
        ->and($bundle->contentSecurityPolicy($base))->toContain("script-src 'self' https://cdn.example.org https://api.example.org;")->not->toContain('unsafe-inline')
        ->and($files['assets/moduli/aaaaaaaaaaaaaaaa.js'])->toBe('window.chat = 1;')
        ->and($files['assets/consenso.js'])->toContain('"consent":true')->not->toContain('window.chat')
        ->and($files['index.html'])->not->toContain('cdn.example.org')
        ->and($files['cookie/index.html'])->toContain('Chat &lt;prova&gt;')->toContain('cdn.example.org, api.example.org')
        ->and($files['privacy/index.html'])->toContain('script aggiunto dall')
        ->and($bundle->version())->not->toBe((new ConsentBundle([], false, [['hash' => str_repeat('b', 64)] + $module]))->version());
});

it('mappe e video: un invito nella pagina, il riquadro solo dopo il consenso, l\'host aperto solo per i riquadri', function () use ($base): void {
    $bundle = new ConsentBundle(['google_maps' => ['embed' => 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3'], 'youtube' => ['video' => 'abcdefghijk']]);
    $files = (new SiteGenerator(null, null, null, false, $bundle))->generate(sitoSpec(), new SiteIdentity('Circolo'));
    $pages = implode('', array_filter($files, static fn (string $path): bool => str_ends_with($path, 'index.html'), ARRAY_FILTER_USE_KEY));

    expect($bundle->categories())->toBe(['media'])
        ->and($bundle->contentSecurityPolicy($base))->toContain("script-src 'self';")->toContain('frame-src https://www.google.com https://www.youtube-nocookie.com')
        ->and($pages)->toContain('data-consent-media="google_maps"')->toContain('data-consent-media="youtube"')->not->toContain('<iframe')->not->toContain('maps/embed')
        ->and($files['index.html'])->toContain('Mostra il video')
        ->and($files['assets/consenso.js'])->toContain('youtube-nocookie.com/embed/');
});

it('prima del consenso nessuna pagina chiede niente a terzi: con tutto acceso i file caricati sono solo nostri', function (): void {
    $module = ['name' => 'Chat', 'category' => 'marketing', 'code' => 'window.chat = 1;', 'sources' => ['https://cdn.example.org/chat.js'], 'hosts' => ['cdn.example.org'], 'hash' => str_repeat('c', 64)];
    $bundle = new ConsentBundle([
        'ga4' => ['id' => 'G-ABC123XYZ9'], 'meta_pixel' => ['id' => '123456789012'], 'gtm' => ['id' => 'GTM-ABC1234'],
        'google_maps' => ['embed' => 'https://www.google.com/maps/embed?pb=!1m18!1m12!1m3'], 'youtube' => ['video' => 'abcdefghijk'], 'vimeo' => ['video' => '123456789'],
    ], false, [$module]);
    $files = (new SiteGenerator(null, null, null, false, $bundle))->generate(sitoSpec(), new SiteIdentity('Circolo'));

    $loaded = [];
    foreach ($files as $path => $content) {
        if (str_ends_with($path, '.html')) {
            // Ciò che il browser scarica da sé: script, riquadri, immagini, fogli di stile. I collegamenti (<a>) non contano.
            preg_match_all('#<(?:script|iframe|img|source|video|audio|embed|object)\b[^>]*?\s(?:src|data)="([^"]*)"|<link\b(?=[^>]*rel="(?:stylesheet|preload|preconnect|dns-prefetch)")[^>]*?href="([^"]*)"#i', $content, $found);
            $loaded = array_merge($loaded, array_filter(array_merge($found[1], $found[2])));
        }
        if (str_ends_with($path, '.css')) {
            expect($content)->not->toContain('@import')->not->toContain('url(http');
        }
    }

    expect($loaded)->not->toBeEmpty()
        ->and(array_values(array_filter($loaded, static fn (string $url): bool => preg_match('#^(?:https?:)?//#i', $url) === 1)))->toBe([])
        ->and($bundle->categories())->toContain('statistics', 'marketing', 'media');
});
