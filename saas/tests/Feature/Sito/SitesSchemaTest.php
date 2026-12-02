<?php

declare(strict_types=1);

use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAsset;
use App\Modules\Sito\Models\SiteVersion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// Tabelle dei siti: più siti per associazione, separazione tra associazioni, indirizzo unico in tutta la piattaforma.
beforeEach(function (): void {
    $this->alpha = $this->createOrg('Circolo Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
});

function sitoNew(string $subdomain, string $label = 'Sito'): Site
{
    return Site::query()->create(['label' => $label, 'subdomain' => $subdomain, 'profile' => 'aps']);
}

it('permette più siti nella stessa associazione', function (): void {
    $this->orgContext()->enter($this->alpha->id);
    sitoNew('alfa');
    sitoNew('alfa-corsi', 'Sito dei corsi');

    expect(Site::query()->count())->toBe(2);
});

it('tiene separati siti, versioni e file tra associazioni', function (): void {
    $this->orgContext()->enter($this->alpha->id);
    $site = sitoNew('alfa');
    SiteVersion::query()->create(['site_id' => $site->id, 'number' => 1, 'spec' => ['version' => 1]]);
    SiteAsset::query()->create(['site_id' => $site->id, 'path' => 'a/b.webp', 'mime' => 'image/webp', 'bytes' => 10]);

    $this->orgContext()->enter($this->beta->id);
    expect(Site::query()->count())->toBe(0)
        ->and(SiteVersion::query()->count())->toBe(0)
        ->and(SiteAsset::query()->count())->toBe(0)
        ->and(DB::table('sites.sites')->count())->toBe(0)
        ->and(DB::table('sites.site_versions')->count())->toBe(0)
        ->and(DB::table('sites.site_assets')->count())->toBe(0);
});

it('non ammette lo stesso indirizzo in due associazioni, né indirizzi non validi', function (): void {
    $this->orgContext()->enter($this->alpha->id);
    sitoNew('comune');

    $this->orgContext()->enter($this->beta->id);
    expect(fn () => sitoNew('comune'))->toThrow(QueryException::class);
});

it('rifiuta indirizzi con maiuscole, punti o trattini ai bordi', function (string $bad): void {
    $this->orgContext()->enter($this->alpha->id);
    expect(fn () => sitoNew($bad))->toThrow(QueryException::class);
})->with(['Alfa', 'a.b', '-alfa', 'alfa-', 'a b']);

it('numera le versioni di un sito senza duplicati', function (): void {
    $this->orgContext()->enter($this->alpha->id);
    $site = sitoNew('alfa');
    SiteVersion::query()->create(['site_id' => $site->id, 'number' => 1, 'spec' => ['version' => 1]]);

    expect(fn () => SiteVersion::query()->create(['site_id' => $site->id, 'number' => 1, 'spec' => ['version' => 1]]))
        ->toThrow(QueryException::class);
});
