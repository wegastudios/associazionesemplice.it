<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Providers;

use App\Modules\Fatturazione\Contracts\EInvoiceUsage;
use App\Modules\Fatturazione\Contracts\SdiBridge;
use App\Modules\Fatturazione\Sdi\FakeSdiBridge;
use App\Modules\Fatturazione\Services\QuotaService;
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
        $this->app->singleton(SdiBridge::class, FakeSdiBridge::class);
        $this->app->singleton(QuotaService::class);
        $this->app->bind(EInvoiceUsage::class, QuotaService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
