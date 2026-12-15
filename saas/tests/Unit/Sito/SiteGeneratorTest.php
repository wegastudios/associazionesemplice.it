<?php

declare(strict_types=1);

use App\Modules\Sito\Contracts\PublicCourse;
use App\Modules\Sito\Contracts\PublicEvent;
use App\Modules\Sito\Contracts\SiteContent;
use App\Modules\Sito\Generator\PrivacyText;
use App\Modules\Sito\Generator\SiteGenerator;
use App\Modules\Sito\Generator\SiteIdentity;
use App\Modules\Sito\Generator\WhatsappNumber;
use App\Modules\Sito\Spec\Palette;
use App\Modules\Sito\Spec\SpecValidator;

/** @return array<string, mixed> */
function sitoSpec(): array
{
    return [
        'version' => 1,
        'profile' => 'aps',
        'theme' => ['palette' => 'mare', 'font' => 'moderno'],
        'site' => ['name' => 'Circolo <Prova>', 'tagline' => 'Un posto per stare insieme'],
        'action' => ['label' => 'Unisciti a noi', 'link' => 'pagina:contatti'],
        'pages' => [
            ['slug' => 'home', 'title' => 'Home', 'sections' => [
                ['id' => 'apertura', 'type' => 'hero', 'variant' => 2, 'props' => [
                    'title' => 'Benvenuti', 'subtitle' => 'Corsi ed eventi', 'cta_label' => 'Scopri', 'cta_link' => 'https://example.org/x?a=1&b=2',
                    'image' => ['asset' => '0b6c8a2e-0000-4000-8000-000000000001', 'alt' => 'La sede'],
                ]],
                ['id' => 'numeri', 'type' => 'numbers', 'props' => ['items' => [['value' => '120', 'label' => 'soci']]]],
                ['id' => 'domande', 'type' => 'faq', 'props' => ['items' => [['question' => 'Come mi iscrivo?', 'answer' => "Scrivici.\n\nTi rispondiamo."]]]],
            ]],
            ['slug' => 'contatti', 'title' => 'Contatti', 'sections' => [
                ['id' => 'contatti', 'type' => 'contact', 'props' => ['title' => 'Scrivici', 'hours' => 'Lun-Ven 17-19']],
            ]],
        ],
    ];
}

it('accetta una specifica valida', function (): void {
    expect(SpecValidator::validate(sitoSpec()))->toBe([]);
});

it('rifiuta campi, sezioni e indirizzi non ammessi', function (): void {
    $spec = sitoSpec();
    $spec['pages'][0]['sections'][0]['props']['cta_link'] = 'javascript:alert(1)';
    $spec['pages'][0]['sections'][1]['props']['extra'] = 'x';
    $spec['pages'][0]['sections'][2]['type'] = 'script';
    $spec['pages'][1]['slug'] = 'Non Valido';
    $errors = implode("\n", SpecValidator::validate($spec));

    expect($errors)->toContain('cta_link')->toContain('extra')->toContain('sections[2].type')->toContain('pages[1].slug');
});

it('richiede la pagina home e varianti esistenti', function (): void {
    $spec = sitoSpec();
    $spec['pages'][0]['slug'] = 'altro';
    $spec['pages'][1]['sections'][0]['variant'] = 9;
    $errors = implode("\n", SpecValidator::validate($spec));

    expect($errors)->toContain('manca la pagina «home»')->toContain('variant');
});

it('ammette solo https, mailto, tel e pagine del sito', function (): void {
    expect(SpecValidator::validLink('https://example.org'))->toBeTrue()
        ->and(SpecValidator::validLink('mailto:info@example.org'))->toBeTrue()
        ->and(SpecValidator::validLink('tel:+390123456789'))->toBeTrue()
        ->and(SpecValidator::validLink('pagina:corsi'))->toBeTrue()
        ->and(SpecValidator::validLink('http://example.org'))->toBeFalse()
        ->and(SpecValidator::validLink('javascript:alert(1)'))->toBeFalse()
        ->and(SpecValidator::validLink('data:text/html,x'))->toBeFalse()
        ->and(SpecValidator::validLink('https://a.org/"onmouseover="x'))->toBeFalse();
});

it('genera HTML statico, con i testi protetti e lo stesso risultato a ogni giro', function (): void {
    $identity = new SiteIdentity('Circolo <Prova>', '12345678901', null, 'Via Roma 1, Napoli', 'info@example.org');
    $generator = new SiteGenerator(static fn (string $id): string => "/m/$id.webp");
    $files = $generator->generate(sitoSpec(), $identity);

    expect(array_keys($files))->toBe(['assets/site.css', 'assets/theme.css', 'index.html', 'contatti/index.html', 'privacy/index.html']);
    $home = $files['index.html'];
    expect($home)->toContain('<h1>Benvenuti</h1>')
        ->toContain('Circolo &lt;Prova&gt;')
        ->not->toContain('<Prova>')
        ->toContain('href="https://example.org/x?a=1&amp;b=2" rel="noopener noreferrer"')
        ->toContain('src="/m/0b6c8a2e-0000-4000-8000-000000000001.webp" alt="La sede"')
        ->toContain('<p>Scrivici.</p><p>Ti rispondiamo.</p>')
        ->toContain('href="/contatti"')
        ->toContain('Codice fiscale: 12345678901')
        ->toContain('<a class="btn fixed-action" href="/contatti">Unisciti a noi</a>');
    expect($files['contatti/index.html'])->toContain('href="../assets/site.css"')
        ->and($generator->generate(sitoSpec(), $identity))->toBe($files);
});

it('non genera da una specifica non valida', function (): void {
    $spec = sitoSpec();
    $spec['theme']['palette'] = 'fluo';
    (new SiteGenerator)->generate($spec, new SiteIdentity('X'));
})->throws(InvalidArgumentException::class);

it('ha palette con contrasto AA tra testo e sfondo, e tra pulsante e testo', function (): void {
    foreach (Palette::cases() as $palette) {
        $c = $palette->colors();
        foreach ([['text', 'bg'], ['text', 'surface'], ['muted', 'bg'], ['muted', 'surface'], ['primary', 'bg'], ['primary', 'surface'], ['on_primary', 'primary']] as [$fg, $bg]) {
            expect(Palette::contrast($c[$fg], $c[$bg]))->toBeGreaterThanOrEqual(4.5, "{$palette->value}: $fg su $bg");
        }
    }
});

it('mette eventi e corsi del gestionale nelle sezioni e genera una pagina per ciascuno', function (): void {
    $spec = sitoSpec();
    $spec['pages'][0]['sections'][] = ['id' => 'eventi', 'type' => 'events', 'props' => ['title' => 'Prossimi eventi', 'limit' => '3']];
    $spec['pages'][0]['sections'][] = ['id' => 'corsi', 'type' => 'courses', 'props' => ['title' => 'Corsi', 'show_prices' => true]];
    expect(SpecValidator::validate($spec))->toBe([]);

    $content = new SiteContent(
        [new PublicEvent('11111111-aaaa-4bbb-8ccc-222222222222', 'Concerto <di Natale>', "Una serata.\n\nIngresso libero.", '2026-12-20 21:00', null, 'Sala Grande', 0, 12, null, '2026-12-01 10:00:00')],
        [new PublicCourse('33333333-aaaa-4bbb-8ccc-444444444444', 'Yoga', 'Per tutti.', [['weekday' => 1, 'from' => '18:00', 'to' => '19:00']], null, 2500, null, null, '2026-12-01 10:00:00')],
    );
    $files = (new SiteGenerator)->generate($spec, new SiteIdentity('Circolo'), $content);

    expect($files['index.html'])->toContain('Concerto &lt;di Natale&gt;')->toContain('20 dicembre 2026, ore 21:00')
        ->toContain('Gratuito')->toContain('href="/eventi/concerto-di-natale-11111111"')
        ->toContain('Lunedì 18:00–19:00')->toContain('25,00 €')->not->toContain('<di Natale>');
    expect($files['eventi/concerto-di-natale-11111111/index.html'])->toContain('12 posti disponibili')
        ->toContain('application/ld+json')->toContain('"startDate":"2026-12-20T21:00"')->toContain('href="../../assets/site.css"');
    expect($files)->toHaveKey('corsi/yoga-33333333/index.html');
});

it('senza eventi mostra un testo di cortesia, non una sezione rotta', function (): void {
    $spec = sitoSpec();
    $spec['pages'][0]['sections'][] = ['id' => 'eventi', 'type' => 'events', 'props' => []];
    $files = (new SiteGenerator)->generate($spec, new SiteIdentity('Circolo'));

    expect($files['index.html'])->toContain('Nessun evento in programma al momento.');
});

it('genera orari, sedi, documenti, sponsor e iscrizione', function (): void {
    $spec = sitoSpec();
    $asset = '0b6c8a2e-0000-4000-8000-000000000002';
    $spec['pages'][0]['sections'] = [
        ['id' => 'orari', 'type' => 'hours', 'props' => ['title' => 'Orari', 'items' => [['label' => 'Lun-Ven', 'hours' => '17-20']]]],
        ['id' => 'sale', 'type' => 'places', 'props' => ['items' => [['name' => 'Sala <Grande>', 'address' => 'Via Roma 1', 'capacity' => '80', 'image' => ['asset' => $asset, 'alt' => 'La sala']]]]],
        ['id' => 'documenti', 'type' => 'documents', 'props' => ['items' => [['title' => 'Statuto', 'link' => 'https://example.org/statuto.pdf', 'description' => 'PDF']]]],
        ['id' => 'sponsor', 'type' => 'sponsors', 'props' => ['items' => [['name' => 'Bar Centrale', 'link' => 'https://example.org'], ['name' => 'Ditta Rossi', 'logo' => ['asset' => $asset, 'alt' => 'Rossi']]]]],
        ['id' => 'iscriviti', 'type' => 'join', 'props' => ['title' => 'Diventa socio', 'label' => 'Iscriviti ora']],
    ];
    expect(SpecValidator::validate($spec))->toBe([]);

    $identity = new SiteIdentity('Circolo', null, null, null, 'info@example.org');
    $without = (new SiteGenerator)->generate($spec, $identity)['index.html'];
    expect($without)->toContain('<dt>Lun-Ven</dt><dd>17-20</dd>')->toContain('Sala &lt;Grande&gt;')->toContain('Capienza: 80')
        ->toContain('href="https://example.org/statuto.pdf"')->toContain('Bar Centrale')->toContain('alt="Rossi"')
        ->toContain('Chiedi informazioni')->toContain('mailto:info@example.org')->not->toContain('Iscriviti ora');

    $with = (new SiteGenerator)->generate($spec, $identity, new SiteContent([], [], 'https://circolo.associazionesemplice.it/area'))['index.html'];
    expect($with)->toContain('href="https://circolo.associazionesemplice.it/area">Iscriviti ora</a>')->not->toContain('Chiedi informazioni');
});

it('aggiunge la pagina privacy con i dati dell\'ente e il link nel piè di pagina', function (): void {
    $identity = new SiteIdentity('Circolo <Prova>', '12345678901', null, 'Via Roma 1, Napoli', 'info@example.org');
    $files = (new SiteGenerator)->generate(sitoSpec(), $identity);

    expect($files['privacy/index.html'])->toContain('Privacy e note legali')->toContain('Circolo &lt;Prova&gt;')->toContain('12345678901')->toContain('info@example.org')
        ->and($files['index.html'])->toContain('<a href="/privacy">Privacy e note legali</a>');
});

it('con l\'indirizzo pubblico genera sitemap, canonical, anteprime social e dati strutturati', function (): void {
    $identity = new SiteIdentity('Circolo Prova', null, null, null, 'info@example.org');
    $files = (new SiteGenerator(null, 'https://prova.associazionesemplice.it'))->generate(sitoSpec(), $identity);

    expect($files['sitemap.xml'])->toContain('<loc>https://prova.associazionesemplice.it/</loc>')->toContain('<loc>https://prova.associazionesemplice.it/contatti</loc>')
        ->toContain('<loc>https://prova.associazionesemplice.it/privacy</loc>')
        ->and($files['index.html'])->toContain('<link rel="canonical" href="https://prova.associazionesemplice.it/">')->toContain('og:title')->toContain('"@type":"Organization"')
        ->and($files['contatti/index.html'])->toContain('href="https://prova.associazionesemplice.it/contatti"')->not->toContain('"@type":"Organization"');

    $senza = (new SiteGenerator)->generate(sitoSpec(), $identity);
    expect($senza)->not->toHaveKey('sitemap.xml')->and($senza['index.html'])->not->toContain('canonical');
});

it('genera la sezione di trasparenza sui contributi, con i testi protetti', function (): void {
    $spec = sitoSpec();
    $spec['pages'][0]['sections'] = [
        ['id' => 'trasparenza', 'type' => 'transparency', 'props' => ['title' => 'Contributi pubblici ricevuti', 'items' => [
            ['grantor' => 'Comune <di Prova>', 'amount' => '1.500,00 €', 'date' => '2025', 'purpose' => 'Contributo per i corsi'],
        ]]],
    ];
    expect(SpecValidator::validate($spec))->toBe([]);

    $html = (new SiteGenerator)->generate($spec, new SiteIdentity('Circolo', null, null, null, 'info@example.org'))['index.html'];
    expect($html)->toContain('Contributi pubblici ricevuti')->toContain('Comune &lt;di Prova&gt;')->toContain('1.500,00 €')->toContain('Contributo per i corsi');

    $spec['pages'][0]['sections'][0]['props']['items'][0]['amount'] = '';
    expect(SpecValidator::validate($spec))->not->toBe([]);
});

// Il server rimanda /x/ a /x con 301: né la sitemap né i link interni devono nominare URL che reindirizzano.
it('la sitemap e i link interni non hanno URL con la barra finale (il server li reindirizza)', function (): void {
    $files = (new SiteGenerator(null, 'https://prova.associazionesemplice.it'))->generate(sitoSpec(), new SiteIdentity('Circolo Prova', null, null, null, 'info@example.org'));

    preg_match_all('#<loc>([^<]+)</loc>#', $files['sitemap.xml'], $locs);
    expect($locs[1])->not->toBeEmpty();
    foreach ($locs[1] as $loc) {
        expect($loc === 'https://prova.associazionesemplice.it/' || ! str_ends_with($loc, '/'))->toBeTrue("sitemap: $loc");
    }
    foreach (array_filter($files, static fn (string $name): bool => str_ends_with($name, '.html'), ARRAY_FILTER_USE_KEY) as $name => $html) {
        preg_match_all('#href="(/[^"]+|https://prova\.associazionesemplice\.it/[^"]+)"#', $html, $hrefs);
        foreach ($hrefs[1] as $href) {
            expect(str_ends_with($href, '/'))->toBeFalse("$name: $href");
        }
    }
});

it('l\'informativa estesa indica titolare, basi giuridiche, responsabile art. 28, giorni dei log e diritti', function (): void {
    $identity = new SiteIdentity('Circolo Prova', '12345678901', null, 'Via Roma 1, Napoli', 'info@example.org', '0811234567');
    $privacy = (new SiteGenerator)->generate(sitoSpec(), $identity)['privacy/index.html'];

    expect($privacy)->toContain('Il titolare del trattamento è Circolo Prova')
        ->toContain('art. 6, par. 1, lett. f')
        ->toContain('responsabile del trattamento ai sensi dell\'art. 28')
        ->toContain('https://associazionesemplice.it/condizioni-gestionale')
        ->toContain('fino a '.PrivacyText::LOG_DAYS.' giorni')
        ->toContain('garanteprivacy.it')
        ->toContain('email info@example.org, telefono 0811234567')
        ->toContain('non usa cookie')
        ->not->toContain('Statistiche anonime');
    expect((new SiteGenerator(null, null, null, true))->generate(sitoSpec(), $identity)['privacy/index.html'])->toContain('Statistiche anonime');
});

it('pulsante WhatsApp fisso: solo se acceso e con un telefono valido, ed è un semplice collegamento', function (): void {
    $identity = new SiteIdentity('Circolo', phone: '333 123 4567');
    $on = sitoSpec();
    $on['site']['whatsapp'] = true;

    expect(SpecValidator::validate($on))->toBe([])
        ->and((new SiteGenerator)->generate($on, $identity)['index.html'])->toContain('href="https://wa.me/393331234567?text=')
        ->and((new SiteGenerator)->generate(sitoSpec(), $identity)['index.html'])->not->toContain('wa.me')
        ->and((new SiteGenerator)->generate($on, new SiteIdentity('Circolo'))['index.html'])->not->toContain('wa.me')
        ->and(WhatsappNumber::from('+44 20 7946 0958'))->toBe('442079460958')
        ->and(WhatsappNumber::from('0039 06 1234567'))->toBe('39061234567')
        ->and(WhatsappNumber::from('12'))->toBeNull();
});

it('gli eventi hanno il calendario per mese, il file .ics, la mappa, la condivisione e i contatti, senza script', function (): void {
    $event = new PublicEvent('0f0e0d0c-0000-4000-8000-000000000001', 'Festa; d\'estate, in piazza', 'Musica.', '2027-06-12 18:30', '2027-06-12 22:00', 'Piazza Roma 1', 0, null, null, '2027-01-01 10:00:00');
    $files = (new SiteGenerator(null, 'https://circolo.example.org'))->generate(sitoSpec(), new SiteIdentity('Circolo', email: 'info@example.org'), new SiteContent([$event]));
    $slug = array_values(array_filter(array_keys($files), static fn (string $p): bool => str_ends_with($p, '/evento.ics')))[0];
    $page = $files[str_replace('evento.ics', 'index.html', $slug)];

    expect($files['eventi/index.html'])->toContain('Giugno 2027')
        ->and($files[$slug])->toContain("DTSTART:20270612T183000\r\n")->toContain('SUMMARY:Festa\; d\'estate\, in piazza')
        ->and($page)->toContain('evento.ics')->toContain('google.com/maps/search')->toContain('wa.me/?text=')->toContain('info@example.org')->not->toContain('<script src')
        ->and((new SiteGenerator)->generate(sitoSpec(), new SiteIdentity('Circolo')))->not->toHaveKey('eventi/index.html');
});

it('il colore del marchio: si scurisce se serve per la leggibilità e arriva nel tema del sito', function (): void {
    $light = Palette::brandPrimary('#ffcc00');
    $dark = Palette::brandPrimary('1F6B3A');
    expect($light['changed'])->toBeTrue()->and(Palette::readable($light['color']))->toBeTrue()
        ->and($dark)->toBe(['color' => '#1f6b3a', 'changed' => false])
        ->and(Palette::brandPrimary('verde'))->toBeNull()
        ->and(Palette::brandPrimary('#abc')['color'])->toStartWith('#');

    $spec = sitoSpec();
    $spec['theme']['primary'] = '#1f6b3a';
    expect(SpecValidator::validate($spec))->toBe([])
        ->and((new SiteGenerator)->generate($spec, new SiteIdentity('Circolo'))['assets/theme.css'])->toContain('--primary:#1f6b3a');
    $spec['theme']['primary'] = '#ffcc00';
    expect(SpecValidator::validate($spec))->not->toBe([]);
    $spec['theme']['primary'] = 'verde';
    expect(SpecValidator::validate($spec))->not->toBe([]);
});
