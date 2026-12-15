<?php

declare(strict_types=1);

namespace App\Modules\Soci\Providers;

use App\Modules\Ai\Contracts\MetricSource;
use App\Modules\Contabilita\Contracts\FiscalYearClosed;
use App\Modules\Contabilita\Contracts\FiscalYearReopened;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\DemoSeeder;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Core\Contracts\PersonDataExport;
use App\Modules\Core\Contracts\ReadableExport;
use App\Modules\Core\Contracts\SetupStep;
use App\Modules\Soci\Console\AutoSuspendCommand;
use App\Modules\Soci\Console\PruneApplicationsCommand;
use App\Modules\Soci\Console\PurgePeopleCommand;
use App\Modules\Soci\Console\SendRemindersCommand;
use App\Modules\Soci\Contracts\ApplicationQuota;
use App\Modules\Soci\Contracts\Audiences;
use App\Modules\Soci\Contracts\DuesReceivables;
use App\Modules\Soci\Contracts\GroupPeople;
use App\Modules\Soci\Contracts\MemberProfiles;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MembershipRealignment;
use App\Modules\Soci\Contracts\People;
use App\Modules\Soci\Contracts\Regulation;
use App\Modules\Soci\Contracts\SiteGuests;
use App\Modules\Soci\Contracts\Supporters;
use App\Modules\Soci\Contracts\Suspensions;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Demo\DemoMembers;
use App\Modules\Soci\Export\SociDataExport;
use App\Modules\Soci\Export\SociPersonData;
use App\Modules\Soci\Export\SociReadableExport;
use App\Modules\Soci\Home\SociHome;
use App\Modules\Soci\Jobs\SendReminderEmail;
use App\Modules\Soci\Metrics\SociMetricSource;
use App\Modules\Soci\Payments\MembershipDues;
use App\Modules\Soci\Services\ApplicationService;
use App\Modules\Soci\Services\AudienceService;
use App\Modules\Soci\Services\DuesReceivablesService;
use App\Modules\Soci\Services\GroupPeopleService;
use App\Modules\Soci\Services\MemberBookSnapshots;
use App\Modules\Soci\Services\MemberProfilesService;
use App\Modules\Soci\Services\MembershipRealigner;
use App\Modules\Soci\Services\MembershipService;
use App\Modules\Soci\Services\PeopleDirectory;
use App\Modules\Soci\Services\PersonDeleteFeatureData;
use App\Modules\Soci\Services\RegulationService;
use App\Modules\Soci\Services\SiteGuestService;
use App\Modules\Soci\Services\SupporterService;
use App\Modules\Soci\Services\SuspensionService;
use App\Modules\Soci\Services\VotingMembersService;
use App\Modules\Soci\Setup\ApplicationsStep;
use App\Modules\Soci\Setup\MembershipStep;
use App\Modules\Soci\Setup\SocialYearStep;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class SociServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([SociHome::class], HomeWidget::TAG);
        $this->app->tag([SociMetricSource::class], MetricSource::TAG);
        $this->app->tag([SociDataExport::class], DataExport::TAG);
        $this->app->tag([SociPersonData::class], PersonDataExport::TAG);
        $this->app->tag([PersonDeleteFeatureData::class], FeatureData::TAG);
        $this->app->tag([SociReadableExport::class], ReadableExport::TAG);
        $this->app->tag([MembershipDues::class], PayableDues::TAG);
        $this->app->tag([DemoMembers::class], DemoSeeder::TAG);
        $this->app->tag([SocialYearStep::class, MembershipStep::class, ApplicationsStep::class], SetupStep::TAG);
        $this->app->bind(Members::class, MembershipService::class);
        $this->app->bind(ApplicationQuota::class, ApplicationService::class);
        $this->app->bind(Regulation::class, RegulationService::class);
        $this->app->bind(DuesReceivables::class, DuesReceivablesService::class);
        $this->app->bind(Suspensions::class, SuspensionService::class);
        $this->app->bind(MembershipRealignment::class, MembershipRealigner::class);
        $this->app->bind(People::class, PeopleDirectory::class);
        $this->app->bind(GroupPeople::class, GroupPeopleService::class);
        $this->app->bind(Audiences::class, AudienceService::class);
        $this->app->bind(VotingMembers::class, VotingMembersService::class);
        $this->app->bind(MemberProfiles::class, MemberProfilesService::class);
        $this->app->bind(Supporters::class, SupporterService::class);
        $this->app->bind(SiteGuests::class, SiteGuestService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');

        // Chiusura e riapertura di un esercizio: il libro soci dell'anno si fotografa e si conserva.
        Event::listen(FiscalYearClosed::class, [MemberBookSnapshots::class, 'take']);
        Event::listen(FiscalYearReopened::class, [MemberBookSnapshots::class, 'supersede']);

        // Domande di adesione: 5 al minuto dallo stesso indirizzo, 50 all'ora per associazione.
        RateLimiter::for('applications', static function (Request $request): array {
            $slug = $request->route('slug');

            return [
                Limit::perMinute(5)->by('application|'.$request->ip()),
                Limit::perHour(50)->by('application-org|'.(is_string($slug) ? $slug : '')),
            ];
        });

        // Conferma della domanda dal link ricevuto per email: 10 al minuto dallo stesso indirizzo.
        RateLimiter::for('applications-confirm', static fn (Request $request): Limit => Limit::perMinute(10)->by('application-confirm-ip|'.$request->ip()));

        // Promemoria in coda: oltre al tetto della posta massiva (ThrottledMail), un limite per associazione da configurazione.
        RateLimiter::for('reminder-mail', static function (object $job): Limit {
            $org = $job instanceof SendReminderEmail ? $job->orgId : '';

            return Limit::perMinute(self::limit('saas.reminders.per_org_per_minute', 5))->by('reminder-mail|'.$org);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([SendRemindersCommand::class, PruneApplicationsCommand::class, PurgePeopleCommand::class, AutoSuspendCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // Il comando si limita ad accodare: se si inchioda, il blocco di sovrapposizione si libera dopo 30 minuti.
                // Alle 10, fuori dalle ore in cui portale e gestionale mandano gli altri avvisi del mattino.
                $schedule->command('saas:reminders:send')->dailyAt('10:23')->withoutOverlapping(30);
                // Domande mai confermate (30 giorni) o respinte (90 giorni): si cancellano ogni notte.
                $schedule->command('saas:applications:prune')->dailyAt('03:41')->withoutOverlapping(30);
                // Persone eliminate ancora da anonimizzare e certificati medici da non conservare più (SAAS_PERSON_DELETE): dopo la
                // finestra dell'azzeramento della demo (03:30-04:00).
                $schedule->command('saas:people:purge')->dailyAt('04:37')->withoutOverlapping(60);
                // Sospensione automatica dei soci (SAAS_MEMBER_SUSPENSION): lavora una volta per anno fiscale finito.
                $schedule->command('saas:members:auto-suspend')->dailyAt('05:13')->withoutOverlapping(60);
            });
        }
    }

    /** Limite dalla configurazione: un numero intero positivo, altrimenti quello di base. */
    private static function limit(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
