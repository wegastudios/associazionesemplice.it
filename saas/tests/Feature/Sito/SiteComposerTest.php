<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Contracts\SiteWriter;
use App\Modules\Sito\Contracts\WriterRequest;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAiTopup;
use App\Modules\Sito\Services\AiQuota;
use App\Modules\Sito\Services\SiteComposer;
use App\Modules\Sito\Services\SiteEditor;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\SpecValidator;

// Rigenerazioni con l'AI: contatore mensile, ricariche, sezioni bloccate, rimborso automatico se l'AI sbaglia.
beforeEach(function (): void {
    config(['saas.site.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 3]], null, null, 'media');
        }
    });
    $this->orgContext()->enter($this->alfa->id);
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-composer');
});

it('scrive lo slogan dal questionario e consuma una rigenerazione', function (): void {
    expect(app(AiQuota::class)->remaining())->toBe(20);

    app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa', ['slogan' => 'Insieme dal 1980']);

    $fresh = Site::query()->findOrFail($this->site->id);
    expect($fresh->draft_spec['site']['tagline'])->toBe('Insieme dal 1980')
        ->and(SpecValidator::validate($fresh->draft_spec))->toBe([])
        ->and(app(AiQuota::class)->remaining())->toBe(19);
});

it('finite le 20 del mese rifiuta; la ricarica più vicina alla scadenza si consuma dopo il mensile', function (): void {
    $quota = app(AiQuota::class);
    config(['saas.site.ai_monthly' => 2]);
    $quota->topUp(1);

    expect($quota->remaining())->toBe(3)
        ->and($quota->consume())->toBeTrue()
        ->and($quota->consume())->toBeTrue()
        ->and(SiteAiTopup::query()->sole()->remaining)->toBe(1)
        ->and($quota->consume())->toBeTrue()
        ->and(SiteAiTopup::query()->sole()->remaining)->toBe(0)
        ->and($quota->consume())->toBeFalse()
        ->and(fn () => app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa'))->toThrow(SiteError::class);
});

it('una ricarica scaduta non conta', function (): void {
    config(['saas.site.ai_monthly' => 0]);
    $quota = app(AiQuota::class);
    $quota->topUp(5);
    SiteAiTopup::query()->update(['expires_at' => now()->subDay()]);

    expect($quota->remaining())->toBe(0)->and($quota->consume())->toBeFalse();
});

it('le sezioni bloccate dal cliente restano com\'erano', function (): void {
    $editor = app(SiteEditor::class);
    $editor->draft($this->site, 'Circolo Alfa');
    $editor->setText($this->site, 'Circolo Alfa', 'home', 'chi-siamo', 'title', 'Il nostro testo');

    app()->bind(SiteWriter::class, fn () => new readonly class implements SiteWriter
    {
        public function write(WriterRequest $request): array
        {
            $spec = App\Modules\Sito\Spec\ProfileTemplates::starter($request->profile, $request->orgName);
            $spec['site']['tagline'] = 'Nuovo slogan';

            return $spec;
        }
    });
    app(SiteComposer::class)->regenerate(Site::query()->findOrFail($this->site->id), 'Circolo Alfa');

    $fresh = Site::query()->findOrFail($this->site->id);
    $about = collect($editor->editable($fresh->draft_spec ?? []))->firstWhere('page', 'home')['sections'];
    expect($fresh->draft_spec['site']['tagline'])->toBe('Nuovo slogan')
        ->and(collect(collect($about)->firstWhere('id', 'chi-siamo')['fields'])->firstWhere('path', 'title')['value'])->toBe('Il nostro testo');
});

it('se l\'AI sbaglia o produce una specifica non valida la rigenerazione non si consuma', function (): void {
    app()->bind(SiteWriter::class, fn () => new readonly class implements SiteWriter
    {
        public function write(WriterRequest $request): array
        {
            throw new RuntimeException('fornitore non raggiungibile');
        }
    });
    expect(fn () => app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa'))->toThrow(SiteError::class)
        ->and(app(AiQuota::class)->remaining())->toBe(20);

    app()->bind(SiteWriter::class, fn () => new readonly class implements SiteWriter
    {
        public function write(WriterRequest $request): array
        {
            return ['version' => 1, 'pages' => 'rotto'];
        }
    });
    expect(fn () => app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa'))->toThrow(SiteError::class)
        ->and(app(AiQuota::class)->remaining())->toBe(20);
});

it('rifiuta un\'indicazione troppo lunga', function (): void {
    expect(fn () => app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa', [], str_repeat('a', 1001)))->toThrow(SiteError::class);
});

it('può riscrivere una sola sezione: il resto della bozza non cambia e una bloccata si rifiuta', function (): void {
    $editor = app(SiteEditor::class);
    $before = $editor->draft($this->site, 'Circolo Alfa');
    app()->bind(SiteWriter::class, fn () => new readonly class implements SiteWriter
    {
        public function write(WriterRequest $request): array
        {
            $spec = $request->current ?? [];
            $spec['site']['tagline'] = 'Da ignorare';
            foreach ($spec['pages'] as $i => $page) {
                foreach ($page['sections'] as $j => $section) {
                    if ($section['id'] === 'chi-siamo') {
                        $spec['pages'][$i]['sections'][$j]['props']['title'] = 'Titolo riscritto';
                    }
                }
            }

            return $spec;
        }
    });
    $only = ['page' => 'home', 'section' => 'chi-siamo'];
    app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa', [], 'più breve', $only);

    $after = Site::query()->findOrFail($this->site->id)->draft_spec ?? [];
    expect($after['site'])->toEqual($before['site'])
        ->and(json_encode($after))->toContain('Titolo riscritto')
        ->and(app(AiQuota::class)->remaining())->toBe(19)
        ->and(fn () => app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa', [], null, ['page' => 'home', 'section' => 'non-c-e']))->toThrow(SiteError::class, 'non c\'è più');

    $editor->setText($this->site, 'Circolo Alfa', 'home', 'chi-siamo', 'title', 'Il mio');
    expect(fn () => app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa', [], null, $only))->toThrow(SiteError::class, 'bloccata')
        ->and(app(AiQuota::class)->remaining())->toBe(19);
});

it('sistema i dettagli della proposta prima del controllo: testi lunghi, chiavi in più, link e varianti', function (): void {
    app()->bind(SiteWriter::class, fn () => new readonly class implements SiteWriter
    {
        public function write(WriterRequest $request): array
        {
            $spec = App\Modules\Sito\Spec\ProfileTemplates::starter($request->profile, $request->orgName);
            $spec['inventato'] = 'x';
            $spec['site']['tagline'] = str_repeat('slogan ', 40);
            $spec['pages'][0]['title'] = str_repeat('t', 200);
            $spec['pages'][0]['sections'][0]['variant'] = '1';
            $spec['pages'][0]['sections'][0]['colore'] = 'rosso';
            $spec['pages'][0]['sections'][0]['props']['cta_link'] = 'javascript:alert(1)';

            return $spec;
        }
    });

    app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa');

    $fresh = Site::query()->findOrFail($this->site->id);
    expect(SpecValidator::validate($fresh->draft_spec))->toBe([])
        ->and(mb_strlen($fresh->draft_spec['site']['tagline']))->toBeLessThanOrEqual(160)
        ->and(mb_strlen($fresh->draft_spec['pages'][0]['title']))->toBeLessThanOrEqual(80)
        ->and($fresh->draft_spec)->not->toHaveKey('inventato')
        ->and(app(AiQuota::class)->remaining())->toBe(19);
});

it('quando la proposta non si può sistemare scrive nel registro solo percorsi e tipo di errore', function (): void {
    app()->bind(SiteWriter::class, fn () => new readonly class implements SiteWriter
    {
        public function write(WriterRequest $request): array
        {
            $spec = App\Modules\Sito\Spec\ProfileTemplates::starter($request->profile, $request->orgName);
            $spec['pages'][0]['slug'] = 'SEGRETO Mario Rossi';

            return $spec;
        }
    });
    $logged = [];
    Illuminate\Support\Facades\Event::listen(Illuminate\Log\Events\MessageLogged::class, function ($m) use (&$logged): void {
        $logged[] = $m->message.' '.json_encode($m->context);
    });

    expect(fn () => app(SiteComposer::class)->regenerate($this->site, 'Circolo Alfa'))->toThrow(SiteError::class)
        ->and(app(AiQuota::class)->remaining())->toBe(20);
    $all = implode("\n", $logged);
    expect($all)->toContain('proposta dell\'AI non valida')->toContain('manca la pagina')
        ->not->toContain('SEGRETO')->not->toContain('Mario Rossi')->not->toContain('Circolo Alfa');
});
