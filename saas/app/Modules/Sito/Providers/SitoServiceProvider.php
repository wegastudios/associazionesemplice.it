<?php

declare(strict_types=1);

namespace App\Modules\Sito\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Add-on «site» (saas/docs/ADDON.md). Sito dell'associazione: editor con l'AI, generatore statico, pubblicazione (saas/docs/SITI.md).
 * Modulo in costruzione: le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 */
final class SitoServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
