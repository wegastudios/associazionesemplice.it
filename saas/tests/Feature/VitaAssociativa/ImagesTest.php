<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\VitaAssociativa\Models\Convention;
use App\Modules\VitaAssociativa\Models\InventoryItem;
use App\Modules\VitaAssociativa\Services\ConventionService;
use App\Modules\VitaAssociativa\Services\ImageStore;
use App\Modules\VitaAssociativa\Services\InventoryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Foto dei beni e logo delle convenzioni (add-on Vita associativa). File e dati inventati.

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

function pngFile(string $name = 'foto.png', string $extra = ''): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "\x89PNG\r\n\x1A\n".str_repeat("\0", 16).$extra);
}

it('regole pure: solo JPG, PNG e WebP veri, non vuoti e fino a 5 MB', function (): void {
    expect(ImageStore::check('a.png', 100, 'image/png'))->toBeNull()
        ->and(ImageStore::check('a.png', 0, 'image/png'))->toContain('vuota')
        ->and(ImageStore::check('a.png', ImageStore::MAX_BYTES + 1, 'image/png'))->toContain('5 MB')
        ->and(ImageStore::check('a.png', 100, 'application/pdf'))->toContain('non è ammessa')
        ->and(ImageStore::check('a.gif', 100, 'image/gif'))->toContain('non è ammessa');
});

it('foto del bene e logo della convenzione: caricamento, sostituzione, apertura, rimozione e cancellazione', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/inventario', ['name' => 'Gazebo', 'quantity' => 2, 'state' => 'good'])->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/convenzioni', ['name' => 'Bar', 'benefit' => 'Sconto', 'audience' => 'all'])->assertRedirect();
    [$item, $conv] = $this->orgContext()->run($this->org->id, fn (): array => [InventoryItem::query()->sole()->id, Convention::query()->sole()->id]);

    $this->actingAs($this->anna)->get("/gestionale/vita-associativa/inventario/{$item}/foto")->assertNotFound();
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/inventario/{$item}/foto", ['image' => pngFile()])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/convenzioni/{$conv}/logo", ['image' => pngFile('logo.png', 'x')])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->get("/gestionale/vita-associativa/inventario/{$item}/foto")->assertOk();
    $this->actingAs($this->anna)->get("/gestionale/vita-associativa/convenzioni/{$conv}/logo")->assertOk();

    $oldPath = $this->orgContext()->run($this->org->id, fn (): string => (string) InventoryItem::query()->sole()->image_path);
    expect(Storage::disk('org_files')->exists($oldPath))->toBeTrue();
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/inventario/{$item}/foto", ['image' => pngFile('nuova.png', 'y')])->assertSessionHasNoErrors();
    expect(Storage::disk('org_files')->exists($oldPath))->toBeFalse();

    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/inventario/{$item}/foto", ['image' => UploadedFile::fake()->createWithContent('doc.pdf', '%PDF-1.4 x')])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/inventario/{$item}/foto", [])->assertSessionHasErrors('form');

    $path = $this->orgContext()->run($this->org->id, fn (): string => (string) InventoryItem::query()->sole()->image_path);
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/inventario/{$item}/foto/togli")->assertRedirect();
    expect(Storage::disk('org_files')->exists($path))->toBeFalse();
    $this->actingAs($this->anna)->get("/gestionale/vita-associativa/inventario/{$item}/foto")->assertNotFound();

    // Togliere la convenzione toglie anche il logo dal disco.
    $logo = $this->orgContext()->run($this->org->id, fn (): string => (string) Convention::query()->sole()->image_path);
    $this->orgContext()->run($this->org->id, function () use ($conv, $item): void {
        app(ConventionService::class)->delete($conv);
        expect(app(ConventionService::class)->all())->toBe([])->and(app(InventoryService::class)->items()[0]['has_image'])->toBeFalse();
    });
    expect(Storage::disk('org_files')->exists($logo))->toBeFalse();
});
