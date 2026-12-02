<?php

declare(strict_types=1);

namespace App\Modules\Sport\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Add-on «sport» (saas/docs/ADDON.md). Sport: discipline, affiliazioni a CONI/RAS ed enti di promozione, assicurazioni, lavoro sportivo.
 * Modulo in costruzione: le voci di menu si registrano qui con il tag MenuSection::TAG, le rotte stanno in Http/routes.php.
 */
final class SportServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
