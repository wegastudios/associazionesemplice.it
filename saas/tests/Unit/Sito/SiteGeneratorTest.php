<?php

declare(strict_types=1);

use App\Modules\Sito\Generator\SiteGenerator;
use App\Modules\Sito\Generator\SiteIdentity;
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

    expect(array_keys($files))->toBe(['assets/site.css', 'assets/theme.css', 'index.html', 'contatti/index.html']);
    $home = $files['index.html'];
    expect($home)->toContain('<h1>Benvenuti</h1>')
        ->toContain('Circolo &lt;Prova&gt;')
        ->not->toContain('<Prova>')
        ->toContain('href="https://example.org/x?a=1&amp;b=2" rel="noopener noreferrer"')
        ->toContain('src="/m/0b6c8a2e-0000-4000-8000-000000000001.webp" alt="La sede"')
        ->toContain('<p>Scrivici.</p><p>Ti rispondiamo.</p>')
        ->toContain('href="/contatti/"')
        ->toContain('Codice fiscale: 12345678901')
        ->toContain('<a class="btn fixed-action" href="/contatti/">Unisciti a noi</a>');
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
