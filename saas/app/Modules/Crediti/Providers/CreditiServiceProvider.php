<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Providers;

use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Crediti\Services\CreditService;
use Illuminate\Support\ServiceProvider;

final class CreditiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Credits::class, CreditService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
