<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Providers;

use App\Modules\Comunicazioni\Console\PurgeBroadcastsCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Add-on «communications» (saas/docs/ADDON.md). Comunicazioni: email a gruppi con storico, SMS, newsletter (Brevo, Mailchimp).
 * Modulo in costruzione: le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 */
final class ComunicazioniServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
        $this->loadViewsFrom(dirname(__DIR__).'/Resources/views', 'comunicazioni');

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeBroadcastsCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // L'elenco dei destinatari si conserva 24 mesi dalla fine dell'invio; ogni notte, fuori dall'azzeramento della demo (03:30-04:00).
                $schedule->command('saas:broadcasts:purge')->dailyAt('04:47')->withoutOverlapping(60);
            });
        }
    }
}
