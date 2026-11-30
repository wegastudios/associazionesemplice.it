<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Providers;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Attivita\Contracts\ActivityOccupancy;
use App\Modules\Attivita\Contracts\CourseRequests;
use App\Modules\Attivita\Contracts\GroupBookings;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Attivita\Demo\DemoActivities;
use App\Modules\Attivita\Export\AttivitaDataExport;
use App\Modules\Attivita\Funds\ActivityFundRules;
use App\Modules\Attivita\Home\ActivitiesHome;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityOccupancyService;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CourseRequestService;
use App\Modules\Attivita\Services\GroupBookingService;
use App\Modules\Attivita\Services\MemberActivitiesService;
use App\Modules\Contabilita\Contracts\FundRules;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\PayableDues;
use Illuminate\Support\ServiceProvider;

final class AttivitaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ActivitiesHome::class], HomeWidget::TAG);
        $this->app->tag([AttivitaDataExport::class], DataExport::TAG);
        $this->app->tag([ActivityDues::class], PayableDues::TAG);
        $this->app->tag([DemoActivities::class], DemoSeeder::TAG);
        $this->app->bind(Activities::class, ActivityService::class);
        $this->app->bind(FundRules::class, ActivityFundRules::class);
        $this->app->bind(ActivityOccupancy::class, ActivityOccupancyService::class);
        $this->app->bind(MemberActivities::class, MemberActivitiesService::class);
        $this->app->bind(GroupBookings::class, GroupBookingService::class);
        $this->app->bind(CourseRequests::class, CourseRequestService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
    }
}
