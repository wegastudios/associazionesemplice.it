<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Providers;

use App\Modules\Comunicazioni\Console\CommunicationsStatusCommand;
use App\Modules\Comunicazioni\Console\PurgeBroadcastsCommand;
use App\Modules\Comunicazioni\Console\RevokeKeysCommand;
use App\Modules\Comunicazioni\Console\SyncNewsletterCommand;
use App\Modules\Comunicazioni\Contracts\MemberNotices;
use App\Modules\Comunicazioni\Contracts\ReminderSms;
use App\Modules\Comunicazioni\Demo\DemoBroadcasts;
use App\Modules\Comunicazioni\Menu\ComunicazioniMenu;
use App\Modules\Comunicazioni\Services\ComunicazioniAddOnData;
use App\Modules\Comunicazioni\Services\ForgetDeletedSubscriber;
use App\Modules\Comunicazioni\Services\MemberNoticesService;
use App\Modules\Comunicazioni\Services\ReminderSmsService;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Soci\Contracts\PersonDeleted;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Add-on «communications» (saas/docs/ADDON.md). Comunicazioni: email a gruppi con storico, SMS, newsletter (Brevo, Mailchimp).
 * Modulo in costruzione: le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 */
final class ComunicazioniServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ReminderSms::class, ReminderSmsService::class);
        $this->app->bind(MemberNotices::class, MemberNoticesService::class);
        $this->app->tag([ComunicazioniMenu::class], MenuSection::TAG);
        $this->app->tag([ComunicazioniAddOnData::class], AddOnData::TAG);
        $this->app->tag([DemoBroadcasts::class], DemoSeeder::TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');

        // Persona eliminata o anonimizzata: esce subito dalla lista della newsletter (il passaggio notturno resta come rete di sicurezza).
        Event::listen(PersonDeleted::class, [ForgetDeletedSubscriber::class, 'handle']);

        if ($this->app->runningInConsole()) {
            $this->commands([CommunicationsStatusCommand::class, PurgeBroadcastsCommand::class, RevokeKeysCommand::class, SyncNewsletterCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // Testo e destinatari: 12 mesi dalla chiusura dell'anno, o 24 dall'invio se non è chiuso (BroadcastService::expiry); ogni notte, fuori dall'azzeramento della demo (03:30-04:00).
                $schedule->command('saas:broadcasts:purge')->dailyAt('04:47')->withoutOverlapping(60);
                // Chi non ha più l'add-on perde subito le chiavi dei fornitori (il resto segue i 12 mesi).
                $schedule->command('saas:communications:revoke-keys')->dailyAt('04:57')->withoutOverlapping(60);
                // La newsletter si allinea una volta a notte con il fornitore scelto dall'associazione.
                $schedule->command('saas:newsletter:sync')->dailyAt('05:17')->withoutOverlapping(120);
            });
        }
    }
}
