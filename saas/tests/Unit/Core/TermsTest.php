<?php

declare(strict_types=1);

use App\Modules\Core\Texts\TermChoice;
use App\Modules\Core\Texts\Terms;

// I casi del plugin (TermsTest), più quelli nuovi del gestionale.

it('mette l\'articolo giusto secondo genere, numero e iniziale', function (string $expected, string $actual): void {
    expect($actual)->toBe($expected);
})->with([
    ['il comitato', Terms::withArticle('comitato', 'm', false)],
    ['del comitato', Terms::withArticle('comitato', 'm', false, 'di')],
    ['dell\'ente no profit', Terms::withArticle('ente no profit', 'm', false, 'di')],
    ['l\'ente no profit', Terms::withArticle('ente no profit', 'm', false)],
    ['lo studente', Terms::withArticle('studente', 'm', false)],
    ['allo zio', Terms::withArticle('zio', 'm', false, 'a')],
    ['gli studenti', Terms::withArticle('studenti', 'm', true)],
    ['la onlus', Terms::withArticle('onlus', 'f', false)],
    ['all\'associata', Terms::withArticle('associata', 'f', false, 'a')],
    ['ai sostenitori', Terms::withArticle('sostenitori', 'm', true, 'a')],
    ['agli iscritti', Terms::withArticle('iscritti', 'm', true, 'a')],
    ['delle iscritte', Terms::withArticle('iscritte', 'f', true, 'di')],
    ['un comitato', Terms::indefinite('comitato', 'm')],
    ['uno zio', Terms::indefinite('zio', 'm')],
    ['un\'associata', Terms::indefinite('associata', 'f')],
    ['una onlus', Terms::indefinite('onlus', 'f')],
]);

it('con le scelte di serie non cambia nulla', function (): void {
    expect(Terms::map('associazione', 'f', 'socio', 'soci', 'm'))->toBe([])
        ->and((new TermChoice('associazione', 'socio'))->apply('Il socio paga'))->toBe('Il socio paga')
        // Una scelta che non c'è più nell'elenco torna a quella di serie.
        ->and((new TermChoice('tolto', 'tolta'))->apply('Il socio dell\'associazione'))->toBe('Il socio dell\'associazione');
});

it('adatta le frasi al tipo di ente', function (): void {
    $m = Terms::map('comitato', 'm', 'socio', 'soci', 'm');
    expect(Terms::apply("L'associazione, dell'associazione, all'associazione, un'associazione e dall'associazione.", $m))->toBe('Il comitato, del comitato, al comitato, un comitato e dal comitato.')
        ->and(Terms::apply('Associazione di prova', $m))->toBe('Comitato di prova')
        ->and(Terms::apply('Non fai più parte dell’associazione.', $m))->toBe('Non fai più parte del comitato.')
        // Solo parole intere: «sociale» e il plurale «associazioni» restano.
        ->and(Terms::apply("I soci dell'anno sociale, associazioni", $m))->toBe("I soci dell'anno sociale, associazioni")
        ->and(Terms::apply("l'associazione e dell'associazione", Terms::map('onlus', 'f', 'socio', 'soci', 'm')))->toBe('la onlus e della onlus');
});

it('adatta le frasi al termine maschile', function (): void {
    $m = Terms::map('associazione', 'f', 'iscritto', 'iscritti', 'm');
    expect(Terms::apply('Il socio paga la quota', $m))->toBe("L'iscritto paga la quota")
        ->and(Terms::apply('ai soci, dei soci e del socio', $m))->toBe("agli iscritti, degli iscritti e dell'iscritto")
        ->and(Terms::apply('nuovo socio, Soci, un socio', $m))->toBe('nuovo iscritto, Iscritti, un iscritto')
        ->and(Terms::apply("anno sociale e dell'associazione", $m))->toBe("anno sociale e dell'associazione");
});

it('concorda articoli, aggettivi e qualifiche al femminile', function (): void {
    $m = Terms::map('associazione', 'f', 'associata', 'associate', 'f');
    expect(Terms::apply('i soci, dei soci, tutti i soci, nuovi soci', $m))->toBe('le associate, delle associate, tutte le associate, nuove associate')
        ->and(Terms::apply('del socio, un socio, questo socio', $m))->toBe("dell'associata, un'associata, questa associata");

    $socia = Terms::map('associazione', 'f', 'socia', 'socie', 'f');
    expect(Terms::apply('Socio fondatore, socio e volontario, soci ordinari', $socia))->toBe('Socia fondatrice, socia e volontaria, socie ordinarie')
        ->and(Terms::apply('Un altro socio ha prenotato per altri soci', $socia))->toBe("Un'altra socia ha prenotato per altre socie");
});

it('non tocca indirizzi web, email e segnaposto', function (): void {
    $m = Terms::map('comitato', 'm', 'iscritto', 'iscritti', 'm');
    expect(Terms::apply('Vai a https://example.org/area-soci/ per i soci, scrivi a soci@example.org', $m))->toBe('Vai a https://example.org/area-soci/ per gli iscritti, scrivi a soci@example.org')
        ->and(Terms::apply('A presto, {associazione}', $m))->toBe('A presto, {associazione}');
});

it('legge gli elenchi aggiunti e le due versioni pronte', function (): void {
    expect(Terms::parseLines("fondazione;f\n\n  \nsolo\nmuseo ; m", 2))->toBe([['fondazione', 'f'], ['museo', 'm']])
        ->and(Terms::entities("Fondazione;f\nmuseo;m"))->toMatchArray(['fondazione' => 'f', 'associazione' => 'f', 'museo' => 'm'])
        ->and(Terms::members('Tesserata;tesserate;f'))->toMatchArray(['tesserata' => ['tesserate', 'f'], 'socio' => ['soci', 'm']])
        ->and((new TermChoice('museo', 'tesserata', "fondazione;f\nmuseo;m", 'tesserata;tesserate;f'))->apply("Ai soci dell'associazione"))->toBe('Alle tesserate del museo');
    foreach (Terms::PRESETS as [$entity, $member]) {
        expect(Terms::ENTITIES)->toHaveKey($entity)->and(Terms::MEMBERS)->toHaveKey($member);
    }
});
