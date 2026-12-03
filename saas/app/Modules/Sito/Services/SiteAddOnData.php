<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAsset;
use Illuminate\Database\DatabaseManager;

/**
 * Dati dell'add-on Sito dell'associazione corrente, per il ritiro (saas/docs/ADDON.md): a fine periodo il sito va offline;
 * testi e immagini restano 12 mesi, poi si cancellano. I file delle immagini si tolgono qui quando arriveranno (tappa delle
 * immagini).
 */
final readonly class SiteAddOnData implements AddOnData
{
    public function __construct(private DatabaseManager $db, private PublishedIndex $index, private SiteAssets $assets) {}

    public function feature(): Feature
    {
        return Feature::Site;
    }

    public function count(): int
    {
        return Site::query()->count() + SiteAsset::query()->count();
    }

    public function purge(): int
    {
        $removed = $this->count();
        // Le versioni e i file seguono il sito (ON DELETE CASCADE); gli indirizzi tornano liberi, dopo un anno dal ritiro.
        $sites = Site::query()->get(['id', 'org_id', 'subdomain']);
        foreach ($sites as $site) {
            $this->index->remove($site->id);
            $this->db->connection('pgsql')->table('core.site_names')->where('name', $site->subdomain)->where('site_id', $site->id)->delete();
        }
        foreach (SiteAsset::query()->get() as $asset) {
            $this->assets->purge($asset);
        }
        Site::query()->delete();

        return $removed;
    }
}
