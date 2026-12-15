<?php

declare(strict_types=1);

use App\Modules\Sito\Contracts\WriterRequest;
use App\Modules\Sito\Services\FakeSiteWriter;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\SectionDefaults;
use App\Modules\Sito\Spec\SectionType;
use App\Modules\Sito\Spec\SpecValidator;

it('riempie i segnaposto dello schema con testi d\'esempio e resta valido', function (): void {
    $sections = [];
    foreach (SectionDefaults::proposable() as $type) {
        $sections[] = ['id' => $type->value, 'type' => $type->value, 'variant' => 1, 'props' => SectionDefaults::props($type, 'Ente')];
    }
    $spec = [
        'version' => SpecValidator::VERSION, 'profile' => 'aps', 'theme' => ['palette' => 'mare', 'font' => 'moderno'],
        'site' => ['name' => 'Ente'], 'action' => ['label' => 'Scrivici', 'link' => 'pagina:contatti'],
        'pages' => [['slug' => 'home', 'title' => 'Home', 'sections' => $sections]],
    ];

    $out = (new FakeSiteWriter)->write(new WriterRequest(Profile::Aps, 'Ente', [], null, $spec));

    $json = json_encode($out, JSON_THROW_ON_ERROR);
    expect($json)->not->toContain('Titolo da scrivere')->not->toContain('Da scrivere')->not->toContain('Qui scriveremo');
    $about = collect($out['pages'][0]['sections'])->firstWhere('type', SectionType::About->value);
    expect($about['props']['title'])->toBe('Chi siamo');
    expect(SpecValidator::validate($out))->toBe([]);
});
