<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Providers;

use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\DocumentRetention;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Core\Contracts\PersonDataExport;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Contracts\PersonDeletionCheck;
use App\Modules\VitaAssociativa\Console\SendLifeNoticesCommand;
use App\Modules\VitaAssociativa\Contracts\MemberLife;
use App\Modules\VitaAssociativa\Contracts\PublicLife;
use App\Modules\VitaAssociativa\Export\VitaAssociativaDataExport;
use App\Modules\VitaAssociativa\Export\VitaAssociativaPersonData;
use App\Modules\VitaAssociativa\Menu\VitaAssociativaMenu;
use App\Modules\VitaAssociativa\Retention\DocumentsRetention;
use App\Modules\VitaAssociativa\Retention\SignedMinutesRetention;
use App\Modules\VitaAssociativa\Services\BoardService;
use App\Modules\VitaAssociativa\Services\InventoryDeletionBlocks;
use App\Modules\VitaAssociativa\Services\MemberLifeService;
use App\Modules\VitaAssociativa\Services\PublicLifeService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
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
        $this->app->bind(PublicLife::class, PublicLifeService::class);
        $this->app->tag([DocumentsRetention::class, SignedMinutesRetention::class], DocumentRetention::TAG);
        $this->app->tag([VitaAssociativaPersonData::class], PersonDataExport::TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
        Event::listen(PersonDeleted::class, [BoardService::class, 'onPersonDeleted']);
        if ($this->app->runningInConsole()) {
            $this->commands([SendLifeNoticesCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // Votazioni aperte o in chiusura e prestiti scaduti: una volta al giorno, in tarda mattinata.
                $schedule->command('saas:life-notices:send')->dailyAt('11:23')->withoutOverlapping(30);
            });
        }
    }
}
