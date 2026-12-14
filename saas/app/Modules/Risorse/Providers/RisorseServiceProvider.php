<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Providers;

use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Risorse\Console\SendResourceRemindersCommand;
use App\Modules\Risorse\Contracts\MemberResources;
use App\Modules\Risorse\Contracts\ResourceBookings;
use App\Modules\Risorse\Contracts\ResourceEntries;
use App\Modules\Risorse\Demo\DemoResources;
use App\Modules\Risorse\Export\RisorseDataExport;
use App\Modules\Risorse\Home\ResourcesHome;
use App\Modules\Risorse\Payments\ReservationDues;
use App\Modules\Risorse\Services\MemberResourcesService;
use App\Modules\Risorse\Services\ReservationDeletionBlocks;
use App\Modules\Risorse\Services\ResourceBookingsService;
use App\Modules\Risorse\Services\ResourceEntryService;
use App\Modules\Soci\Contracts\PersonDeletionCheck;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class RisorseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ResourcesHome::class], HomeWidget::TAG);
        $this->app->tag([RisorseDataExport::class], DataExport::TAG);
        $this->app->tag([ReservationDues::class], PayableDues::TAG);
        $this->app->tag([ReservationDeletionBlocks::class], PersonDeletionCheck::TAG);
        $this->app->tag([DemoResources::class], DemoSeeder::TAG);
        $this->app->bind(MemberResources::class, MemberResourcesService::class);
        $this->app->bind(ResourceBookings::class, ResourceBookingsService::class);
        $this->app->bind(ResourceEntries::class, ResourceEntryService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([SendResourceRemindersCommand::class]);
            // Promemoria delle prenotazioni: ogni ora (come il cron del plugin), solo dove le email delle risorse sono accese.
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('saas:resource-reminders:send')->hourlyAt(41)->withoutOverlapping(30);
            });
        }
    }
}
