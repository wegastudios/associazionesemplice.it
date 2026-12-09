<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Providers;

use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Soci\Contracts\PersonDeletionCheck;
use App\Modules\VitaAssociativa\Contracts\MemberLife;
use App\Modules\VitaAssociativa\Export\VitaAssociativaDataExport;
use App\Modules\VitaAssociativa\Menu\VitaAssociativaMenu;
use App\Modules\VitaAssociativa\Services\InventoryDeletionBlocks;
use App\Modules\VitaAssociativa\Services\MemberLifeService;
use Illuminate\Support\ServiceProvider;

/**
 * Add-on «association_life» (saas/docs/ADDON.md). Vita associativa: assemblee con deleghe e numero legale, votazioni, verbali, archivio documenti, inventario, convenzioni.
 * Modulo in costruzione: le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 */
final class VitaAssociativaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([VitaAssociativaMenu::class], MenuSection::TAG);
        $this->app->tag([VitaAssociativaDataExport::class], DataExport::TAG);
        $this->app->tag([InventoryDeletionBlocks::class], PersonDeletionCheck::TAG);
        $this->app->bind(MemberLife::class, MemberLifeService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
