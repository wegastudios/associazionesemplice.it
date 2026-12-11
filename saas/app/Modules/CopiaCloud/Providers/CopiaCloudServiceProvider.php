<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Providers;

use App\Modules\CopiaCloud\Console\CopyDocumentsCommand;
use App\Modules\CopiaCloud\Destinations\CloudDestination;
use App\Modules\CopiaCloud\Destinations\GoogleDrive;
use App\Modules\CopiaCloud\Destinations\OneDrive;
use App\Modules\CopiaCloud\Home\CloudCopyHome;
use App\Modules\CopiaCloud\Menu\CloudCopyMenu;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\MenuSection;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/** Copia dei documenti nel cloud dell'associazione (docs/COPIA_CLOUD.md). Spenta di partenza: SAAS_CLOUD_COPY. */
final class CopiaCloudServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([GoogleDrive::class, OneDrive::class], CloudDestination::TAG);
        $this->app->tag([CloudCopyMenu::class], MenuSection::TAG);
        $this->app->tag([CloudCopyHome::class], HomeWidget::TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([CopyDocumentsCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('saas:cloud:copy')->hourlyAt(37)->withoutOverlapping(180);
            });
        }
    }
}
