<?php

declare(strict_types=1);

namespace App\Modules\Sito\Providers;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Core\Contracts\SiteHosts;
use App\Modules\Core\Contracts\SubdomainNameSource;
use App\Modules\Sito\Console\PurgeSiteUsageCommand;
use App\Modules\Sito\Contracts\SiteModeration;
use App\Modules\Sito\Contracts\SiteModuleReview;
use App\Modules\Sito\Contracts\SiteSupportTickets;
use App\Modules\Sito\Contracts\SiteWriter;
use App\Modules\Sito\Contracts\StructureProposer;
use App\Modules\Sito\Http\Middleware\ServeSiteOnOwnDomain;
use App\Modules\Sito\Menu\SitoMenu;
use App\Modules\Sito\Services\CentralSiteModeration;
use App\Modules\Sito\Services\CentralSiteModuleReview;
use App\Modules\Sito\Services\FakeSiteWriter;
use App\Modules\Sito\Services\FakeStructureProposer;
use App\Modules\Sito\Services\HttpSiteSupportTickets;
use App\Modules\Sito\Services\PublishedSiteHosts;
use App\Modules\Sito\Services\SiteAddOnData;
use App\Modules\Sito\Services\SiteNames;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\ServiceProvider;

/**
 * Add-on «site» (saas/docs/ADDON.md). Sito dell'associazione: editor con l'AI, generatore statico, pubblicazione (saas/docs/SITI.md).
 * Modulo in costruzione: le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 */
final class SitoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SiteNames::class);
        // Il fornitore AI sta dietro SiteWriter: finché non è scelto, lo scrittore di prova (nessuna chiamata esterna).
        $this->app->bind(SiteWriter::class, FakeSiteWriter::class);
        $this->app->bind(StructureProposer::class, FakeStructureProposer::class);
        // Moderazione dello staff: legge e sospende fuori dall'RLS delle associazioni.
        $this->app->bind(SiteModeration::class, CentralSiteModeration::class);
        $this->app->bind(SiteModuleReview::class, CentralSiteModuleReview::class);
        $this->app->bind(SiteSupportTickets::class, HttpSiteSupportTickets::class);
        // Core lascia passare sui sottodomini solo i siti pubblicati (RestrictToAppHost).
        $this->app->bind(SiteHosts::class, PublishedSiteHosts::class);
        // Gli indirizzi dei siti contano nel controllo «nome libero» anche con l'add-on spento.
        $this->app->tag([SiteNames::class], SubdomainNameSource::TAG);
        $this->app->tag([SiteAddOnData::class], AddOnData::TAG);
        $this->app->tag([SitoMenu::class], MenuSection::TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
        // Il sito sull'indirizzo proprio dell'associazione si serve prima del routing.
        $kernel = $this->app->make(HttpKernel::class);
        if ($kernel instanceof Kernel) {
            $kernel->prependMiddleware(ServeSiteOnOwnDomain::class);
        }
        if ($this->app->runningInConsole()) {
            $this->commands([PurgeSiteUsageCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('saas:site:purge-usage')->dailyAt('05:07')->withoutOverlapping(60);
            });
        }
    }
}
