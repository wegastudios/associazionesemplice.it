<?php

declare(strict_types=1);

use App\Modules\Ai\Contracts\ImageGeneration;
use App\Modules\Ai\Services\AiKeys;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAsset;
use App\Modules\Sito\Services\ImageProcessor;
use App\Modules\Sito\Services\PublishService;
use App\Modules\Sito\Services\SiteAssets;
use App\Modules\Sito\Services\SiteEditor;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Support\Facades\Http;

// Immagini del sito: tipo dai byte, ridimensionate e ricodificate in WebP senza dati nascosti, cifrate, nello spazio del piano.
function pngBytes(int $w, int $h): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 200, 30, 30));
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

beforeEach(function (): void {
    if (! function_exists('imagewebp')) {
        $this->markTestSkipped('GD con WebP non disponibile');
    }
    config(['saas.site.enabled' => true, 'saas.members_domain' => 'associazionesemplice.it']);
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
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-immagini');
    $this->assets = app(SiteAssets::class);
});

it('ricodifica in WebP, rimpicciolisce e rifiuta ciò che non è un\'immagine ammessa', function (): void {
    $small = ImageProcessor::process(pngBytes(40, 30));
    $big = ImageProcessor::process(pngBytes(3000, 1000));

    expect($small['mime'])->toBe('image/webp')->and($small['width'])->toBe(40)->and(getimagesizefromstring($small['bytes'])[2] ?? 0)->toBe(IMAGETYPE_WEBP)
        ->and($big['width'])->toBe(ImageProcessor::MAX_SIDE)->and($big['height'])->toBe(640)
        ->and(fn () => ImageProcessor::process('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->toThrow(SiteError::class)
        ->and(fn () => ImageProcessor::process('non sono un\'immagine'))->toThrow(SiteError::class)
        ->and(fn () => ImageProcessor::process(''))->toThrow(SiteError::class);
});

it('salva l\'immagine cifrata e la rilegge uguale', function (): void {
    $asset = $this->assets->add($this->site, pngBytes(60, 40), '  Il nostro logo  ');

    expect($asset->mime)->toBe('image/webp')->and($asset->alt)->toBe('Il nostro logo')->and($asset->width)->toBe(60)
        ->and(getimagesizefromstring((string) $this->assets->bytes($asset))[0] ?? 0)->toBe(60);
});

it('rispetta lo spazio del piano: se è esaurito non salva nulla', function (): void {
    app()->instance(StorageQuota::class, new class implements StorageQuota
    {
        public function assertRoom(string $orgId, int $incomingBytes): void
        {
            throw new StorageFull('Lo spazio del piano è esaurito.');
        }
    });

    expect(fn () => app(SiteAssets::class)->add($this->site, pngBytes(20, 20)))->toThrow(SiteError::class, 'spazio del piano')
        ->and(SiteAsset::query()->count())->toBe(0);
});

it('un\'immagine usata dal sito non si toglie; una libera sì, con il suo file', function (): void {
    $used = $this->assets->add($this->site, pngBytes(20, 20));
    $free = $this->assets->add($this->site, pngBytes(30, 30));
    $site = Site::query()->findOrFail($this->site->id);
    $site->draft_spec = ['version' => 1, 'pages' => [['slug' => 'home', 'sections' => [['props' => ['image' => ['asset' => $used->id]]]]]]];
    $site->save();

    expect(fn () => $this->assets->remove($site, $used->id))->toThrow(SiteError::class, 'usata');
    $this->assets->remove($site, $free->id);

    expect(SiteAsset::query()->count())->toBe(1)->and(fn () => $this->assets->remove($site, $free->id))->toThrow(SiteError::class, 'non trovata');
});

it('sul sito pubblicato l\'immagine esce da /media con cache e intestazioni di sicurezza; da bozza no', function (): void {
    $asset = $this->assets->add($this->site, pngBytes(50, 50));
    $host = 'http://alfa-immagini.associazionesemplice.it';
    app(PublishService::class)->publish(Site::query()->findOrFail($this->site->id), 'Circolo Alfa');
    $this->orgContext()->enter($this->alfa->id);

    $r = $this->get($host.'/media/'.$asset->id.'.webp')->assertOk();
    expect($r->headers->get('Content-Type'))->toBe('image/webp')->and($r->headers->get('Cache-Control'))->toContain('max-age=86400')
        ->and($r->headers->get('Content-Security-Policy'))->toContain("script-src 'none'");
    $this->get($host.'/media/00000000-0000-4000-8000-000000000000.webp')->assertNotFound();

    $this->orgContext()->enter($this->alfa->id);
    app(PublishService::class)->unpublish(Site::query()->findOrFail($this->site->id));
    $this->get($host.'/media/'.$asset->id.'.webp')->assertNotFound();
});

it('cancellare il sito toglie anche i file delle immagini', function (): void {
    $this->assets->add($this->site, pngBytes(20, 20));
    app(SiteService::class)->delete(Site::query()->findOrFail($this->site->id));

    expect(SiteAsset::query()->count())->toBe(0);
});

it('mette e toglie un\'immagine in un posto della sezione; solo dove un\'immagine ci sta', function (): void {
    $editor = app(SiteEditor::class);
    $asset = $this->assets->add($this->site, pngBytes(40, 40), 'La sede');
    $site = Site::query()->findOrFail($this->site->id);
    $editor->draft($site, 'Circolo Alfa');
    $slots = $editor->imageSlots(Site::query()->findOrFail($this->site->id)->draft_spec ?? []);
    $hero = collect($slots)->firstWhere('path', 'image');

    expect($hero)->not->toBeNull()->and($hero['asset'])->toBeNull();

    $editor->setImage($site, 'Circolo Alfa', $hero['page'], $hero['section'], 'image', $asset->id, 'La sede');
    $after = collect($editor->imageSlots(Site::query()->findOrFail($this->site->id)->draft_spec ?? []))->firstWhere('section', $hero['section']);
    expect($after['asset'])->toBe($asset->id)
        ->and(fn () => $this->assets->remove(Site::query()->findOrFail($this->site->id), $asset->id))->toThrow(SiteError::class, 'usata');

    $editor->setImage(Site::query()->findOrFail($this->site->id), 'Circolo Alfa', $hero['page'], $hero['section'], 'image', null);
    expect(collect($editor->imageSlots(Site::query()->findOrFail($this->site->id)->draft_spec ?? []))->firstWhere('section', $hero['section'])['asset'])->toBeNull()
        ->and(fn () => $editor->setImage($site, 'Circolo Alfa', $hero['page'], $hero['section'], 'title', $asset->id))->toThrow(SiteError::class);
});

it('con la chiave dell\'associazione l\'AI crea un\'immagine che entra nella libreria', function (): void {
    config(['saas.ai_byok.enabled' => true]);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 3], 'ai_byok' => []], null, null, 'media');
        }
    });
    $this->orgContext()->enter($this->alfa->id);
    app(AiKeys::class)->save('openai', 'gpt-4o-mini', 'chiave-prova');
    Http::fake(['api.openai.com/v1/images/generations' => Http::response(['data' => [['b64_json' => base64_encode(pngBytes(64, 64))]]])]);

    $image = app(ImageGeneration::class)->generate('Un logo semplice');
    $asset = $this->assets->add($this->site, $image->bytes, 'Logo');

    expect($asset->mime)->toBe('image/webp')->and($asset->width)->toBe(64)->and(SiteAsset::query()->count())->toBe(1);
});
