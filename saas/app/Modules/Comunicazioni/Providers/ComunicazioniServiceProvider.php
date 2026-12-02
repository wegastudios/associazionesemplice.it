<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Providers;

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
    }
}
