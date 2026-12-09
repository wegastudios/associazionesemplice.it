<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\VitaAssociativa\Models\Document;
use App\Modules\VitaAssociativa\Services\DocumentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Archivio documenti (add-on Vita associativa). File e dati inventati.

beforeEach(function (): void {
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $this->org = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->anna, OrgRole::Owner);
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

function documents(): DocumentService
{
    return app(DocumentService::class);
}

function docPdf(string $name = 'statuto.pdf', string $content = '%PDF-1.4 statuto del circolo'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

/** @param  array<string, mixed>  $extra */
function docForm(array $extra = []): array
{
    return $extra + ['title' => 'Statuto', 'category' => 'Statuto', 'visibility' => 'staff'];
}

it('carica un documento cifrato, lo apre con la riga nel registro e lo toglie cancellando il file', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $d = documents()->save(null, docForm(['doc_date' => '2026-01-15']), docPdf());
        expect($d->file_name)->toBe('statuto.pdf')->and($d->file_path)->not->toBeNull()->and(documents()->all())->toHaveCount(1)
            ->and(documents()->categories())->toContain('Statuto', 'Regolamenti');
        $path = (string) $d->file_path;
        expect(Storage::disk('org_files')->exists($path))->toBeTrue();

        // Cambia i dati e sostituisce il file: il vecchio sparisce dal disco.
        $d2 = documents()->save($d->id, docForm(['title' => 'Statuto 2026']), docPdf('statuto-nuovo.pdf', '%PDF-1.4 nuovo'));
        expect($d2->title)->toBe('Statuto 2026')->and($d2->file_name)->toBe('statuto-nuovo.pdf')->and(Storage::disk('org_files')->exists($path))->toBeFalse();

        $newPath = (string) $d2->fresh()?->file_path;
        documents()->delete($d->id);
        expect(documents()->all())->toBe([])->and(Storage::disk('org_files')->exists($newPath))->toBeFalse();
    });
});

it('rifiuta file e dati non validi senza registrare niente', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        expect(fn () => documents()->save(null, docForm(['title' => '']), docPdf()))->toThrow(InvalidArgumentException::class, 'titolo')
            ->and(fn () => documents()->save(null, docForm(['visibility' => 'boh']), docPdf()))->toThrow(InvalidArgumentException::class, 'chi può vedere')
            ->and(fn () => documents()->save(null, docForm(['doc_date' => '31/12/2026']), docPdf()))->toThrow(InvalidArgumentException::class, 'Data')
            ->and(fn () => documents()->save(null, docForm(), null))->toThrow(InvalidArgumentException::class, 'Scegli il file')
            ->and(fn () => documents()->save(null, docForm(), UploadedFile::fake()->createWithContent('virus.exe', "MZ\x90\x00")))->toThrow(InvalidArgumentException::class, 'non è ammesso')
            ->and(fn () => documents()->save(null, docForm(), UploadedFile::fake()->createWithContent('vuoto.pdf', '')))->toThrow(InvalidArgumentException::class, 'vuoto');
        expect(Document::query()->count())->toBe(0);
    });
});

it('le pagine: senza pacchetto non esistono, con il pacchetto elenco, caricamento, apertura e CSV', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/documenti', docForm() + ['file' => docPdf()])->assertRedirect()->assertSessionHasNoErrors();
    $id = $this->orgContext()->run($this->org->id, fn (): string => Document::query()->sole()->id);

    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/documenti')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('VitaAssociativa/Documenti')->has('documents', 1)->where('documents.0.title', 'Statuto'));
    $this->actingAs($this->anna)->get("/gestionale/vita-associativa/documenti/{$id}/apri")->assertOk();
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/documenti.csv')->assertOk()->assertSee('Statuto');
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/documenti/{$id}", docForm(['title' => 'Statuto bis']))->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/documenti', docForm())->assertSessionHasErrors('form');

    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null, null, 'media');
        }
    });
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/documenti')->assertNotFound();
});
