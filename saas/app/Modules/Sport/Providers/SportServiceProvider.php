<?php

declare(strict_types=1);

namespace App\Modules\Sport\Providers;

use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Sport\Export\SportDataExport;
use App\Modules\Sport\Home\SportHome;
use App\Modules\Sport\Menu\SportMenu;
use App\Modules\Sport\Services\AffiliationService;
use App\Modules\Sport\Services\InsuranceService;
use App\Modules\Sport\Services\WorkService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Add-on «sport» (saas/docs/ADDON.md). Sport: discipline, affiliazioni a CONI/RAS ed enti di promozione, assicurazioni, lavoro sportivo.
 * Le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 */
final class SportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([SportMenu::class], MenuSection::TAG);
        $this->app->tag([SportHome::class], HomeWidget::TAG);
        $this->app->tag([SportDataExport::class], DataExport::TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
        // Persona eliminata: le sue tessere degli enti si cancellano.
        Event::listen(PersonDeleted::class, [AffiliationService::class, 'onPersonDeleted']);
        Event::listen(PersonDeleted::class, [InsuranceService::class, 'onPersonDeleted']);
        Event::listen(PersonDeleted::class, [WorkService::class, 'onPersonDeleted']);
    }
}
