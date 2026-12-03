<?php

declare(strict_types=1);

use App\Modules\Sito\Generator\SiteGenerator;
use App\Modules\Sito\Generator\SiteIdentity;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\ProfileTemplates;
use App\Modules\Sito\Spec\SpecValidator;

it('ogni profilo parte da una specifica valida che si genera in HTML', function (Profile $profile): void {
    $spec = ProfileTemplates::starter($profile, 'Circolo di prova');

    expect(SpecValidator::validate($spec))->toBe([])
        ->and($spec['action']['label'])->toBe($profile->defaultAction());
    $files = (new SiteGenerator)->generate($spec, new SiteIdentity('Circolo di prova'));
    expect($files)->toHaveKey('index.html')->and($files['index.html'])->toContain('Circolo di prova');
})->with(Profile::cases());

it('senza nome usa un nome di cortesia e taglia i nomi troppo lunghi', function (): void {
    expect(ProfileTemplates::starter(Profile::Aps, '  ')['site'])->toMatchArray(['name' => 'La nostra associazione']);
    $long = ProfileTemplates::starter(Profile::Odv, str_repeat('a', 300));
    expect(mb_strlen($long['site']['name']))->toBe(100)->and(SpecValidator::validate($long))->toBe([]);
});

it('le società sportive hanno la pagina sulla tutela dei minori, le altre no', function (): void {
    $slugs = static fn (Profile $p): array => array_column(ProfileTemplates::starter($p, 'Circolo')['pages'], 'slug');

    expect($slugs(Profile::Asd))->toContain('tutela-minori')->and($slugs(Profile::Aps))->not->toContain('tutela-minori')->and($slugs(Profile::Odv))->not->toContain('tutela-minori');
});
