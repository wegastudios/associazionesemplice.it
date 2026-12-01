<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Providers;

use App\Modules\Attivita\Contracts\EnrollmentClosed;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\PayableChoices;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Crediti\Contracts\CoinCoverage;
use App\Modules\Crediti\Contracts\CourseCoins;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Crediti\Contracts\LessonCancelledCoins;
use App\Modules\Crediti\Contracts\LiveCharges;
use App\Modules\Crediti\Export\CreditiDataExport;
use App\Modules\Crediti\Home\CreditsHome;
use App\Modules\Crediti\Payments\CreditPackDues;
use App\Modules\Crediti\Services\ChargeService;
use App\Modules\Crediti\Services\CourseCoinCoverage;
use App\Modules\Crediti\Services\CourseCoinService;
use App\Modules\Crediti\Services\CreditFeatureData;
use App\Modules\Crediti\Services\CreditService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class CreditiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Credits::class, CreditService::class);
        $this->app->tag([CreditsHome::class], HomeWidget::TAG);
        $this->app->tag([CreditiDataExport::class], DataExport::TAG);
        $this->app->tag([CreditFeatureData::class], FeatureData::TAG);
        $this->app->bind(LiveCharges::class, ChargeService::class);
        $this->app->bind(CoinCoverage::class, CourseCoinCoverage::class);
        $this->app->bind(CourseCoins::class, CourseCoinService::class);
        $this->app->bind(LessonCancelledCoins::class, CourseCoinService::class);
        $this->app->tag([CreditPackDues::class], PayableDues::TAG);
        $this->app->tag([CreditPackDues::class], PayableChoices::CHOICES_TAG);
    }

    public function boot(): void
    {
        // Iscrizione a un corso chiusa: i mesi pagati in moneta dopo l'ultimo mese dovuto si restituiscono.
        Event::listen(EnrollmentClosed::class, [CourseCoinService::class, 'enrollmentClosed']);
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
