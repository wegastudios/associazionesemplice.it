<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAiTopup;
use App\Modules\Sito\Models\SiteAiUsage;
use App\Modules\Sito\Models\SiteAsset;
use Illuminate\Database\DatabaseManager;

/**
 * Dati dell'add-on Sito dell'associazione corrente, per il ritiro (saas/docs/ADDON.md): a fine periodo il sito va offline;
 * testi e immagini restano 12 mesi, poi si cancellano con i contatori delle rigenerazioni. I file delle immagini si tolgono qui quando arriveranno (tappa delle
 * immagini).
 */
final readonly class SiteAddOnData implements AddOnData
{
    public function __construct(private DatabaseManager $db, private PublishedIndex $index, private SiteAssets $assets, private SiteModules $modules) {}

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
            $this->modules->purgeSite($site->org_id, $site->id);
            $this->db->connection('pgsql')->table('core.site_names')->where('name', $site->subdomain)->where('site_id', $site->id)->delete();
        }
        foreach (SiteAsset::query()->get() as $asset) {
            $this->assets->purge($asset);
        }
        Site::query()->delete();
        // Anche i contatori delle rigenerazioni e le ricariche, come per gli altri add-on (titolare, 10/12/2026).
        foreach ([SiteAiUsage::query()->delete(), SiteAiTopup::query()->delete()] as $deleted) {
            $removed += is_int($deleted) ? $deleted : 0;
        }

        return $removed;
    }
}
