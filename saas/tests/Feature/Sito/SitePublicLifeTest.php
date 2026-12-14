<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Contracts\SiteContent;
use App\Modules\Sito\Generator\SiteGenerator;
use App\Modules\Sito\Generator\SiteIdentity;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\ProfileTemplates;
use App\Modules\VitaAssociativa\Contracts\PublicLife;
use App\Modules\VitaAssociativa\Models\Convention;
use App\Modules\VitaAssociativa\Models\Document;
use Illuminate\Support\Str;

// Sul sito solo ciò che l'associazione ha reso pubblico: documenti «Pubblico (sul sito)» e convenzioni spuntate, mai il codice sconto.
it('elenca solo documenti e convenzioni pubblici e validi', function (): void {
    config(['saas.association_life.enabled' => true]);
    $org = $this->createOrg('Circolo Alfa');
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $this->orgContext()->enter($org->id);
    foreach (['public' => 'Statuto', 'members' => 'Verbale', 'staff' => 'Nota interna'] as $visibility => $title) {
        Document::query()->create(['title' => $title, 'visibility' => $visibility, 'file_path' => 'x/'.Str::uuid(), 'file_name' => 'a.pdf', 'file_mime' => 'application/pdf', 'file_size' => 2048, 'file_sha256' => str_repeat('a', 64)]);
    }
    $base = ['benefit' => 'Sconto 10%', 'code' => 'SEGRETO', 'is_public' => true];
    Convention::query()->create(['name' => 'Libreria', 'website' => 'javascript:alert(1)'] + $base);
    Convention::query()->create(['name' => 'Scaduta', 'valid_to' => now()->subDays(3)] + $base);
    Convention::query()->create(['name' => 'Riservata', 'is_public' => false] + $base);

    $life = app(PublicLife::class);
    $content = new SiteContent(documents: $life->documents(), conventions: $life->conventions());
    $files = (new SiteGenerator)->generate(ProfileTemplates::starter(Profile::Aps, 'Circolo Alfa'), new SiteIdentity('Circolo Alfa'), $content);

    expect(array_column($content->documents, 'title'))->toBe(['Statuto'])
        ->and(array_column($content->conventions, 'name'))->toBe(['Libreria'])
        ->and($files['documenti/index.html'])->toContain('Statuto')->not->toContain('Nota interna')
        ->and($files['convenzioni/index.html'])->toContain('Libreria')->not->toContain('SEGRETO')->not->toContain('javascript:')
        ->and($files['index.html'])->toContain('/documenti')
        ->and($life->documentFile((string) Document::query()->where('title', 'Verbale')->value('id')))->toBeNull();
});
