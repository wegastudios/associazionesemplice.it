<?php

declare(strict_types=1);

namespace App\Modules\Backup\Providers;

use App\Modules\Backup\BackupConfig;
use App\Modules\Backup\Backups;
use App\Modules\Backup\Console\BackupDumpCommand;
use App\Modules\Backup\Console\BackupExternalCommand;
use App\Modules\Backup\Console\BackupPruneCommand;
use App\Modules\Backup\Console\BackupRestoreTestCommand;
use App\Modules\Backup\Console\BackupUsageOpenCommand;
use App\Modules\Backup\Contracts\BackupCompression;
use App\Modules\Backup\Contracts\ExternalCopy;
use App\Modules\Backup\ExternalCopyService;
use App\Modules\Backup\PgDumpCompression;
use App\Modules\Core\Contracts\DatabaseNames;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

final class BackupServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Backups::class, static fn (Application $app): Backups => new Backups(
            $app->make(DatabaseNames::class),
            $app->make(DatabaseManager::class),
            $app->make(BackupConfig::class),
            Storage::disk('backups'),
            $app->make(PgDumpCompression::class),
        ));
        $this->app->bind(BackupCompression::class, PgDumpCompression::class);
        $this->app->bind(ExternalCopy::class, ExternalCopyService::class);
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([BackupDumpCommand::class, BackupRestoreTestCommand::class, BackupPruneCommand::class, BackupExternalCommand::class, BackupUsageOpenCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if ($this->app->environment(['production', 'staging'])) {
                $schedule->command('saas:backup:dump')->hourlyAt(7)->withoutOverlapping(50);
                $schedule->command('saas:backup:prune')->dailyAt('05:11');
                // Copia esterna (4/12/2026): dopo i dump; il comando non fa nulla finché non è accesa e attivata.
                $schedule->command('saas:backup:external')->hourlyAt(37)->withoutOverlapping(55);
            }
            if ($this->app->environment('staging') && $this->app->make(BackupConfig::class)->hasKeyPair()) {
                $schedule->command('saas:backup:restore-test')->weeklyOn(1, '06:17')->withoutOverlapping();
            }
        });
    }
}
