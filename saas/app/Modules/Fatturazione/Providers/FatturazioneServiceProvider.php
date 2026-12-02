<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Add-on «einvoice» (saas/docs/ADDON.md). Fattura elettronica: XML FatturaPA, invio e ricezione via SDI con il ponte del portale, conservazione.
 * Modulo in costruzione: le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 */
final class FatturazioneServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
