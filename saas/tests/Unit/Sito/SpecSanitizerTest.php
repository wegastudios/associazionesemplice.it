<?php

declare(strict_types=1);

use App\Modules\Sito\Byok\ByokSiteWriter;
use App\Modules\Sito\Byok\SitePrompt;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\ProfileTemplates;
use App\Modules\Sito\Spec\SpecSanitizer;
use App\Modules\Sito\Spec\SpecValidator;

const SANITIZER_ASSET = '0b7a9a52-3c1b-4a5e-9d3f-1c2b3a4d5e6f';

/** @return array<string, mixed> */
function bozzaSanitizer(): array
{
    $spec = ProfileTemplates::starter(Profile::Aps, 'Ente');
    $spec['pages'][0]['sections'][0]['props']['image'] = ['asset' => SANITIZER_ASSET, 'alt' => 'Il circolo'];

    return $spec;
}

it('una proposta già valida non cambia', function (): void {
    $spec = bozzaSanitizer();

    expect(SpecSanitizer::clean($spec, $spec))->toEqual($spec);
});

it('accorcia i testi, toglie chiavi e link non ammessi e corregge la variante', function (): void {
    $current = bozzaSanitizer();
    $new = $current;
    $new['extra'] = 1;
    $new['site']['name'] = str_repeat('N', 300);
    $new['pages'][0]['sections'][0]['variant'] = '1';
    $new['pages'][0]['sections'][0]['zzz'] = 'x';
    $new['pages'][0]['sections'][0]['props']['subtitle'] = str_repeat('s', 500);
    $new['pages'][0]['sections'][0]['props']['cta_link'] = 'http://non-https.example';
    $new['pages'][0]['sections'][0]['props']['altro'] = 'x';

    $out = SpecSanitizer::clean($new, $current);

    expect($out)->not->toHaveKey('extra')
        ->and(mb_strlen($out['site']['name']))->toBe(120)
        ->and($out['pages'][0]['sections'][0])->not->toHaveKey('zzz')
        ->and($out['pages'][0]['sections'][0]['variant'])->toBe(1)
        ->and(mb_strlen($out['pages'][0]['sections'][0]['props']['subtitle']))->toBe(300)
        ->and($out['pages'][0]['sections'][0]['props'])->not->toHaveKey('cta_link')->not->toHaveKey('altro')
        ->and(SpecValidator::validate($out))->toBe([]);
});

it('non lascia perdere le immagini del cliente e toglie quelle inventate', function (): void {
    $current = bozzaSanitizer();
    $new = $current;
    unset($new['pages'][0]['sections'][0]['props']['image']);
    $new['pages'][0]['sections'][2]['props']['image'] = ['asset' => 'ffffffff-ffff-4fff-8fff-ffffffffffff'];

    $out = SpecSanitizer::clean($new, $current);

    expect($out['pages'][0]['sections'][0]['props']['image'])->toBe(['asset' => SANITIZER_ASSET, 'alt' => 'Il circolo'])
        ->and(json_encode($out))->not->toContain('ffffffff-ffff')
        ->and(SpecValidator::validate($out))->toBe([]);
});

it('la trasparenza non la scrive l\'AI: resta quella di prima', function (): void {
    $current = bozzaSanitizer();
    $current['pages'][0]['sections'][] = ['id' => 'trasparenza', 'type' => 'transparency', 'variant' => 1, 'props' => ['title' => 'Contributi', 'items' => [['grantor' => 'Comune', 'amount' => '100 €']]]];
    $new = $current;
    $new['pages'][0]['sections'][count($new['pages'][0]['sections']) - 1]['props']['items'][0]['grantor'] = 'Inventato';
    expect(SpecSanitizer::clean($new, $current)['pages'][0]['sections'])->toEqual($current['pages'][0]['sections']);

    // omessa dall'AI: si rimette
    $omitted = $current;
    array_pop($omitted['pages'][0]['sections']);
    $out = SpecSanitizer::clean($omitted, $current);
    expect(collect($out['pages'][0]['sections'])->pluck('type')->all())->toContain('transparency');

    // nuova, mai esistita: si toglie
    $fresh = bozzaSanitizer();
    $fresh['pages'][0]['sections'][] = $current['pages'][0]['sections'][count($current['pages'][0]['sections']) - 1];
    expect(collect(SpecSanitizer::clean($fresh, bozzaSanitizer())['pages'][0]['sections'])->pluck('type')->all())->not->toContain('transparency');
});

it('quel che non si può sistemare resta non valido', function (): void {
    $current = bozzaSanitizer();
    $new = $current;
    $new['pages'][0]['sections'][0]['props']['title'] = '';
    $out = SpecSanitizer::clean($new, $current);

    expect(SpecValidator::validate($out))->not->toBe([]);
});

it('il riepilogo degli errori ha percorsi e tipo, mai testi', function (): void {
    $lines = SpecSanitizer::summarize([
        'pages[0].sections[1].props.title: obbligatorio.',
        'pages[0].Mario Rossi: campo non previsto.',
        'Mario Rossi.cognome: campo non previsto.',
    ]);

    expect($lines[0])->toBe('pages[0].sections[1].props.title → obbligatorio.')
        ->and(implode(' ', $lines))->not->toContain('Mario')->not->toContain('Rossi');
});

it('il JSON si legge anche con una frase prima o dopo o in un blocco di codice', function (): void {
    $json = '{"version":1,"pages":[]}';

    expect(ByokSiteWriter::extract($json))->toBe(['version' => 1, 'pages' => []])
        ->and(ByokSiteWriter::extract("Ecco il sito:\n".$json."\nSpero vada bene."))->toBe(['version' => 1, 'pages' => []])
        ->and(ByokSiteWriter::extract("```json\n".$json."\n```"))->toBe(['version' => 1, 'pages' => []])
        ->and(ByokSiteWriter::extract('nessun oggetto qui'))->toBeNull()
        ->and(ByokSiteWriter::extract('[1,2]'))->toBeNull();
});

it('le istruzioni all\'AI spiegano l\'asterisco, i massimi, gli id e le immagini', function (): void {
    $prompt = SitePrompt::system();

    expect($prompt)->toContain('obbligatorio')->toContain('site.name 120')->toContain('site.tagline 160')
        ->toContain('title di ogni pagina 80')->toContain('description di ogni pagina 200')
        ->toContain('numero intero')->toContain('identiche');
});
