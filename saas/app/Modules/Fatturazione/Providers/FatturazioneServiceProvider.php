<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Providers;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\DocumentRetention;
use App\Modules\Core\Contracts\FiscalRuleSet;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Fatturazione\Console\DigestCommand;
use App\Modules\Fatturazione\Console\FetchInboxCommand;
use App\Modules\Fatturazione\Console\TrialCommand;
use App\Modules\Fatturazione\Contracts\EInvoiceUsage;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Export\EInvoiceDataExport;
use App\Modules\Fatturazione\Menu\FatturazioneMenu;
use App\Modules\Fatturazione\Retention\EInvoiceFilesRetention;
use App\Modules\Fatturazione\Rules\InvoiceFiscalRules;
use App\Modules\Fatturazione\Sdi\FakeSdiBridge;
use App\Modules\Fatturazione\Sdi\PortalSdiBridge;
use App\Modules\Fatturazione\Services\EInvoiceAddOnData;
use App\Modules\Fatturazione\Services\QuotaService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Add-on «einvoice» (saas/docs/ADDON.md). Fattura elettronica: XML FatturaPA, invio e ricezione via SDI con il ponte del portale, conservazione.
 * Modulo in costruzione: le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 * Finché il ponte vero non c'è, `SdiBridge` è quello finto: nessun invio esce dal gestionale.
 */
final class FatturazioneServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // `saas.einvoice_bridge`: «fake» (di partenza, nessun invio esce) o «portal» (ponte del portale, simulato o vero).
        $this->app->singleton(SdiBridge::class, fn (Application $app): SdiBridge => config('saas.einvoice_bridge', 'fake') === 'portal'
            ? $app->make(PortalSdiBridge::class)
            : $app->make(FakeSdiBridge::class));
        $this->app->singleton(QuotaService::class);
        $this->app->bind(EInvoiceUsage::class, QuotaService::class);
        $this->app->tag([FatturazioneMenu::class], MenuSection::TAG);
        $this->app->tag([EInvoiceDataExport::class], DataExport::TAG);
        $this->app->tag([EInvoiceAddOnData::class], AddOnData::TAG);
        $this->app->tag([InvoiceFiscalRules::class], FiscalRuleSet::TAG);
        $this->app->tag([EInvoiceFilesRetention::class], DocumentRetention::TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([DigestCommand::class, FetchInboxCommand::class, TrialCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // Le passive si scaricano ogni mezz'ora, solo per chi ha la fattura elettronica accesa; la ricezione non passa dalla quota.
                $schedule->command('saas:einvoice:fetch')->everyThirtyMinutes()->withoutOverlapping(60);
                // Le impronte di XML e ricevute si registrano ogni notte e si ricontrollano.
                $schedule->command('saas:einvoice:digest')->dailyAt('02:17')->withoutOverlapping(60);
            });
        }
    }
}
