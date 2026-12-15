<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;

// Colori del sito: palette verificate o colore ufficiale dell'ente, scurito se serve; l'AI non lo cambia.
beforeEach(function (): void {
    config(['saas.site.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 2]], null, null, 'media');
        }
    });
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'T', 'profile' => 'aps', 'subdomain' => 'alfa-colori']);
    $this->id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);
    $this->url = "/gestionale/sito/{$this->id}/colori";
    $this->theme = fn (): array => $this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($this->id)->draft_spec['theme'] ?? []);
});

it('salva il colore ufficiale, lo scurisce se troppo chiaro e permette di tornare alla palette', function (): void {
    $this->actingAs($this->anna)->put($this->url, ['primary' => '#1F6B3A'])->assertSessionHasNoErrors();
    expect(($this->theme)()['primary'])->toBe('#1f6b3a');

    $this->actingAs($this->anna)->put($this->url, ['primary' => '#ffcc00'])->assertSessionHas('status');
    expect(($this->theme)()['primary'])->not->toBe('#ffcc00');

    $this->actingAs($this->anna)->put($this->url, ['primary' => 'verde'])->assertSessionHasErrors('colors');

    $this->actingAs($this->anna)->put($this->url, ['palette' => 'bosco', 'reset' => true])->assertSessionHasNoErrors();
    expect(($this->theme)())->toMatchArray(['palette' => 'bosco'])->not->toHaveKey('primary');
    $this->actingAs($this->anna)->put($this->url, ['palette' => 'fluo'])->assertSessionHasErrors('palette');
});

it('il logo va nell\'intestazione, resta dopo la riscrittura e si propongono i suoi colori', function (): void {
    $img = imagecreatetruecolor(60, 60);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 255, 255, 255));
    imagefilledrectangle($img, 5, 5, 40, 40, (int) imagecolorallocate($img, 200, 30, 40));
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    expect(App\Modules\Sito\Services\LogoColors::from($png)[0])->toBe('#c81e28')
        ->and(App\Modules\Sito\Services\LogoColors::from('non è un\'immagine'))->toBe([]);

    $this->actingAs($this->anna)->post("/gestionale/sito/{$this->id}/logo", ['logo' => Illuminate\Http\UploadedFile::fake()->createWithContent('logo.png', $png)])->assertSessionHasNoErrors();
    $logo = fn () => $this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($this->id)->draft_spec['site']['logo'] ?? null);
    expect($logo()['asset'])->toBeString();
    $this->actingAs($this->anna)->get("/gestionale/sito/{$this->id}")->assertInertia(fn ($p) => $p->where('theme.logo', $logo()['asset'])->where('theme.suggested.0', '#c81e28'));

    $spec = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($this->id)->draft_spec);
    $html = (new App\Modules\Sito\Generator\SiteGenerator)->generate($spec, new App\Modules\Sito\Generator\SiteIdentity('Circolo'))['index.html'];
    expect($html)->toContain('class="brand"')->toContain('/media/'.$logo()['asset'].'.webp');

    $this->actingAs($this->anna)->delete("/gestionale/sito/{$this->id}/logo")->assertSessionHasNoErrors();
    expect($logo())->toBeNull();
});
