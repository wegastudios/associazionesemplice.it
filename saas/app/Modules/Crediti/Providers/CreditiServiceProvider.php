<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Providers;

use App\Modules\Core\Contracts\PayableChoices;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Crediti\Contracts\LiveCharges;
use App\Modules\Crediti\Payments\CreditPackDues;
use App\Modules\Crediti\Services\ChargeService;
use App\Modules\Crediti\Services\CreditService;
use Illuminate\Support\ServiceProvider;

final class CreditiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Credits::class, CreditService::class);
        $this->app->bind(LiveCharges::class, ChargeService::class);
        $this->app->tag([CreditPackDues::class], PayableDues::TAG);
        $this->app->tag([CreditPackDues::class], PayableChoices::CHOICES_TAG);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
