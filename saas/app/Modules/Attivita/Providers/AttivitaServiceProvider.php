<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Providers;

use App\Modules\Ai\Contracts\MetricSource;
use App\Modules\Attivita\Console\ReleaseBookingHoldsCommand;
use App\Modules\Attivita\Console\RunPublicRequestsCommand;
use App\Modules\Attivita\Console\SendActivityRemindersCommand;
use App\Modules\Attivita\Console\SendCourseDueRemindersCommand;
use App\Modules\Attivita\Console\SendCreditNoticesCommand;
use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Attivita\Contracts\ActivityOccupancy;
use App\Modules\Attivita\Contracts\ActivityParticipants;
use App\Modules\Attivita\Contracts\CourseRequests;
use App\Modules\Attivita\Contracts\EventStaffDesk;
use App\Modules\Attivita\Contracts\GroupBookings;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Attivita\Contracts\PersonActivities;
use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Attivita\Demo\DemoActivities;
use App\Modules\Attivita\Demo\DemoBookableEvent;
use App\Modules\Attivita\Demo\DemoLessonsAndFunds;
use App\Modules\Attivita\Export\AttivitaDataExport;
use App\Modules\Attivita\Export\AttivitaPersonData;
use App\Modules\Attivita\Funds\ActivityFundRules;
use App\Modules\Attivita\Home\ActivitiesHome;
use App\Modules\Attivita\Metrics\ActivityMetricSource;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityOccupancyService;
use App\Modules\Attivita\Services\ActivityParticipantsService;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttestatoService;
use App\Modules\Attivita\Services\CourseRequestService;
use App\Modules\Attivita\Services\EventStaffService;
use App\Modules\Attivita\Services\ForgetDeletedPerson;
use App\Modules\Attivita\Services\GroupBookingService;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\LessonCreditYear;
use App\Modules\Attivita\Services\LessonsFeatureData;
use App\Modules\Attivita\Services\MemberActivitiesService;
use App\Modules\Attivita\Services\PersonActivityHistory;
use App\Modules\Attivita\Services\PersonDeletionBlocks;
use App\Modules\Attivita\Services\PublicActivityService;
use App\Modules\Attivita\Services\PublicRequestService;
use App\Modules\Contabilita\Contracts\FiscalYearClosed;
use App\Modules\Contabilita\Contracts\FiscalYearReopened;
use App\Modules\Contabilita\Contracts\FundRules;
use App\Modules\Contabilita\Contracts\YearCloseNote;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Core\Contracts\PersonDataExport;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Contracts\PersonDeletionCheck;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class AttivitaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ActivitiesHome::class], HomeWidget::TAG);
        $this->app->tag([ActivityMetricSource::class], MetricSource::TAG);
        $this->app->tag([LessonCreditYear::class], YearCloseNote::TAG);
        $this->app->tag([AttivitaDataExport::class], DataExport::TAG);
        $this->app->tag([AttivitaPersonData::class], PersonDataExport::TAG);
        $this->app->tag([LessonsFeatureData::class], FeatureData::TAG);
        $this->app->tag([ActivityDues::class], PayableDues::TAG);
        $this->app->tag([PersonDeletionBlocks::class], PersonDeletionCheck::TAG);
        $this->app->tag([DemoActivities::class, DemoLessonsAndFunds::class, DemoBookableEvent::class], DemoSeeder::TAG);
        $this->app->bind(Activities::class, ActivityService::class);
        $this->app->bind(FundRules::class, ActivityFundRules::class);
        $this->app->bind(ActivityOccupancy::class, ActivityOccupancyService::class);
        $this->app->bind(ActivityParticipants::class, ActivityParticipantsService::class);
        $this->app->bind(PublicActivities::class, PublicActivityService::class);
        $this->app->bind(PublicRequests::class, PublicRequestService::class);
        $this->app->bind(MemberActivities::class, MemberActivitiesService::class);
        $this->app->bind(PersonActivities::class, PersonActivityHistory::class);
        $this->app->bind(GroupBookings::class, GroupBookingService::class);
        $this->app->bind(CourseRequests::class, CourseRequestService::class);
        $this->app->bind(EventStaffDesk::class, EventStaffService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');

        // Chiusura e riapertura di un anno fiscale: gli importi a favore ancora aperti si fotografano (C6, Q13).
        Event::listen(FiscalYearClosed::class, [LessonCreditYear::class, 'take']);
        Event::listen(FiscalYearReopened::class, [LessonCreditYear::class, 'supersede']);
        // Persona eliminata: quello che ha ancora a favore nei corsi si chiude.
        Event::listen(PersonDeleted::class, [LessonCreditService::class, 'onPersonDeleted']);
        // Persona eliminata: richieste di iscrizione in attesa chiuse e «pagato da» dei corsi tolto.
        Event::listen(PersonDeleted::class, [ForgetDeletedPerson::class, 'handle']);
        Event::listen(PersonDeleted::class, [AttestatoService::class, 'onPersonDeleted']);

        if ($this->app->runningInConsole()) {
            $this->commands([SendCreditNoticesCommand::class, SendActivityRemindersCommand::class, SendCourseDueRemindersCommand::class, ReleaseBookingHoldsCommand::class, RunPublicRequestsCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // Avvisi degli importi a favore in scadenza: una volta al giorno, dopo i promemoria delle tessere.
                $schedule->command('saas:course-credits:notify')->dailyAt('10:47')->withoutOverlapping(30);
                // Promemoria «domani» di date prenotate e turni delle lezioni (piano turni, PR 7): nel pomeriggio del giorno prima.
                $schedule->command('saas:activity-reminders:send')->dailyAt('16:17')->withoutOverlapping(30);
                // Posti non pagati entro le ore dell'evento: ogni ora (come il cron del plugin), solo dove l'interruttore è acceso.
                $schedule->command('saas:booking-holds:release')->hourlyAt(23)->withoutOverlapping(30);
                // Richieste di posto dal sito: posti non pagati liberati, richieste mai confermate o vecchie cancellate (come il cron orario del plugin).
                $schedule->command('saas:public-requests:run')->hourlyAt(29)->withoutOverlapping(30);
                // Promemoria della mensilità non pagata: una volta al giorno, la mattina dopo l'ultima lezione del mese.
                $schedule->command('saas:course-dues:send')->dailyAt('10:37')->withoutOverlapping(30);
            });
        }
    }
}
