<?php

declare(strict_types=1);

namespace App\Modules\Portale\Providers;

use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\OrgAccessChanged;
use App\Modules\Core\Contracts\SubdomainNameSource;
use App\Modules\Portale\Console\ExpireDocumentsCommand;
use App\Modules\Portale\Console\ImportPortalDbCommand;
use App\Modules\Portale\Console\PurgeExpiredCommand;
use App\Modules\Portale\Console\RefreshSubscriptionLinesCommand;
use App\Modules\Portale\Console\RetireAddOnsCommand;
use App\Modules\Portale\Console\SendLifecycleNoticesCommand;
use App\Modules\Portale\Console\SendUsageCommand;
use App\Modules\Portale\Console\SuspendExpiredCommand;
use App\Modules\Portale\Console\TrialEInvoiceCommand;
use App\Modules\Portale\Console\TrialFeatureCommand;
use App\Modules\Portale\Console\TrialMemberAreaCommand;
use App\Modules\Portale\Console\VerifyDomainsCommand;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\LifecyclePolicy;
use App\Modules\Portale\Contracts\PortalNotifier;
use App\Modules\Portale\Contracts\PortalSigner;
use App\Modules\Portale\Contracts\Recharges;
use App\Modules\Portale\Contracts\StaffAccess;
use App\Modules\Portale\Entitlements\AddOnGate;
use App\Modules\Portale\Entitlements\CatalogLifecyclePolicy;
use App\Modules\Portale\Entitlements\DomainDns;
use App\Modules\Portale\Entitlements\EntitlementReader;
use App\Modules\Portale\Entitlements\NameHolds;
use App\Modules\Portale\Entitlements\RechargeLines;
use App\Modules\Portale\Entitlements\SystemDns;
use App\Modules\Portale\Http\Middleware\RequireAddOn;
use App\Modules\Portale\Http\Middleware\RequireFullAccount;
use App\Modules\Portale\Http\Middleware\RequirePackage;
use App\Modules\Portale\Jwt\ConfigPortalSigner;
use App\Modules\Portale\Notifications\PortalNotifications;
use App\Modules\Portale\Staff\PortalStaffAccess;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class PortaleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Una copia per richiesta o per lavoro in coda: i diritti letti non restano in memoria oltre.
        $this->app->scoped(EntitlementReader::class);
        $this->app->scoped(Entitlements::class, static fn (Application $app): EntitlementReader => $app->make(EntitlementReader::class));
        // Controllo unico degli add-on (interruttore e pacchetto): una copia per richiesta, come i diritti.
        $this->app->scoped(AddOns::class, AddOnGate::class);
        // Le riserve dei nomi (contratto v3) contano nel controllo unico del nome libero.
        $this->app->tag([NameHolds::class], SubdomainNameSource::TAG);
        $this->app->scoped(LifecyclePolicy::class, CatalogLifecyclePolicy::class);
        $this->app->singleton(PortalNotifier::class, PortalNotifications::class);
        $this->app->singleton(PortalSigner::class, ConfigPortalSigner::class);
        $this->app->bind(Recharges::class, RechargeLines::class);
        $this->app->singleton(StaffAccess::class, PortalStaffAccess::class);
        $this->app->singleton(DomainDns::class, SystemDns::class);
    }

    public function boot(Router $router): void
    {
        // Stato o diritti cambiati fuori dal portale (sospensione, chiusura, demo): via la copia dei diritti (H20).
        Event::listen(OrgAccessChanged::class, static function (OrgAccessChanged $e): void {
            resolve(EntitlementReader::class)->forget($e->orgId);
        });

        $router->aliasMiddleware('package', RequirePackage::class);
        $router->aliasMiddleware('addon', RequireAddOn::class);
        $router->aliasMiddleware('exports.allowed', RequireFullAccount::class);

        // Solo il catalogo pubblico (senza firma); le API firmate hanno i due secchi di ThrottlePortalApi.
        RateLimiter::for('portal-api', static fn (Request $request): Limit => Limit::perMinute(120)->by('portal|'.$request->ip()));

        // Con la cache delle rotte il file non si esegue (H18).
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SendUsageCommand::class, SuspendExpiredCommand::class, PurgeExpiredCommand::class, SendLifecycleNoticesCommand::class, VerifyDomainsCommand::class, ImportPortalDbCommand::class, TrialMemberAreaCommand::class, TrialEInvoiceCommand::class, TrialFeatureCommand::class, RefreshSubscriptionLinesCommand::class, RetireAddOnsCommand::class, ExpireDocumentsCommand::class]);

            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('saas:portal:usage')->dailyAt('04:23')->withoutOverlapping()->appendOutputTo(storage_path('logs/portal-usage.log'));
                $schedule->command('saas:portal:suspend-expired')->dailyAt('00:41')->withoutOverlapping();
                // Abbonamenti v3: add-on ritirati o scaduti tolti il giorno dopo l'ultimo pagato, anche senza invii del portale.
                $schedule->command('saas:portal:refresh-lines')->dailyAt('00:53')->withoutOverlapping();
                // Add-on tolti: dopo il ricalcolo delle righe; avvisi e cancellazione solo con saas.addons.purge_enabled.
                $schedule->command('saas:addons:retire')->dailyAt('01:07')->withoutOverlapping();
                // File dei documenti a fine conservazione (9/12/2026): avvisi e cancellazione solo con saas.addons.purge_enabled.
                $schedule->command('saas:documents:expire')->dailyAt('01:27')->withoutOverlapping()->when(static fn (): bool => config('saas.addons.purge_enabled') === true)
                    ->appendOutputTo(storage_path('logs/documents-expire.log'));
                // La cancellazione dei dati scaduti parte solo con l'interruttore acceso (saas.portal.purge_enabled).
                $schedule->command('saas:portal:purge-expired')->dailyAt('01:17')->withoutOverlapping()->when(static fn (): bool => config('saas.portal.purge_enabled') === true);
                // Alle 9: alle 8 manda la sua posta il portale, che conta sullo stesso tetto orario dell'account di posta.
                $schedule->command('saas:portal:lifecycle-notices')->dailyAt('09:10')->withoutOverlapping()->when(static fn (): bool => config('saas.portal.notices_enabled') === true);
                $schedule->command('saas:portal:verify-domains')->hourly()->withoutOverlapping();
            });
        }
    }
}
