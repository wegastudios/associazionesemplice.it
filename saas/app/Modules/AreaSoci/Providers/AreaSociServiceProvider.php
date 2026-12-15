<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Providers;

use App\Modules\AreaSoci\Console\CheckSumUpPaymentsCommand;
use App\Modules\AreaSoci\Console\CheckWalletCertificateCommand;
use App\Modules\AreaSoci\Console\PruneMemberAccessCommand;
use App\Modules\AreaSoci\Console\RequeueWebhookEventsCommand;
use App\Modules\AreaSoci\Console\RevokeMemberAppCommand;
use App\Modules\AreaSoci\Console\WalletRemindersCommand;
use App\Modules\AreaSoci\Contracts\MemberNotifications;
use App\Modules\AreaSoci\Home\PaymentsHome;
use App\Modules\AreaSoci\Http\Middleware\AuthenticateMember;
use App\Modules\AreaSoci\Http\Middleware\IdentifyMemberOrg;
use App\Modules\AreaSoci\Http\Middleware\RequireRules;
use App\Modules\AreaSoci\Menu\MemberAppMenu;
use App\Modules\AreaSoci\Payments\ApplicationPaymentsService;
use App\Modules\AreaSoci\Push\MemberPush;
use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\ForgetDeletedMember;
use App\Modules\AreaSoci\Services\MemberAppAddOnData;
use App\Modules\AreaSoci\Services\MemberDonationInvites;
use App\Modules\AreaSoci\Setup\MemberAreaAddressStep;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\ApplicationPayments;
use App\Modules\Core\Contracts\DonationInvites;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Core\Contracts\SetupStep;
use App\Modules\Soci\Contracts\PersonDeleted;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AreaSociServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PaymentsHome::class], HomeWidget::TAG);
        $this->app->tag([MemberAreaAddressStep::class], SetupStep::TAG);
        $this->app->scoped(CurrentMember::class);
        $this->app->bind(DonationInvites::class, MemberDonationInvites::class);
        $this->app->bind(ApplicationPayments::class, ApplicationPaymentsService::class);
        // App dei soci (add-on member_app): voce di menu, dati da cancellare senza l'add-on, notifiche per gli altri moduli.
        $this->app->tag([MemberAppMenu::class], MenuSection::TAG);
        $this->app->tag([MemberAppAddOnData::class], AddOnData::TAG);
        $this->app->bind(MemberNotifications::class, MemberPush::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('member-org', IdentifyMemberOrg::class);
        $router->aliasMiddleware('member', AuthenticateMember::class);
        $router->aliasMiddleware('member-rules', RequireRules::class);
        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');

        // Persona eliminata: accessi all'area soci cancellati, nome tolto dalle voci dei pagamenti online.
        Event::listen(PersonDeleted::class, [ForgetDeletedMember::class, 'handle']);

        // Azioni dei soci collegati, ogni 10 minuti: per socio (dal cookie di sessione, in impronta) e per indirizzo IP.
        //   member-book: prenota (eventi, risorse) e lista d'attesa; member-cancel: annulla; member-profile: recapiti;
        //   member-receipt: PDF delle ricevute; member-pay-result: esito dei pagamenti.
        foreach (['member-book' => [20, 60], 'member-cancel' => [20, 60], 'member-profile' => [10, 30], 'member-receipt' => [30, 100], 'member-pay-result' => [60, 200]] as $name => [$perMember, $perIp]) {
            RateLimiter::for($name, static function (Request $request) use ($name, $perMember, $perIp): array {
                $cookie = $request->cookie(AuthenticateMember::cookieName($request));

                return [
                    Limit::perMinutes(10, $perMember)->by($name.'|'.(is_string($cookie) && $cookie !== '' ? hash('sha256', $cookie) : 'ip-'.$request->ip())),
                    Limit::perMinutes(10, $perIp)->by($name.'-ip|'.$request->ip()),
                ];
            });
        }

        // Verifica in due passaggi dei soci: contatori propri (il «throttle:N,M» semplice conta insieme tutte le rotte dello stesso
        // dominio e indirizzo, e chi è appena entrato resterebbe bloccato). I codici sbagliati li conta MemberTwoFactor per persona.
        RateLimiter::for('member-bank', static fn (Request $request): Limit => Limit::perHour(5)->by('member-bank|'.$request->ip()));
        RateLimiter::for('member-tfa', static fn (Request $request): Limit => Limit::perMinutes(10, 30)->by('member-tfa|'.$request->ip()));
        RateLimiter::for('member-tfa-reset', static fn (Request $request): Limit => Limit::perHour(5)->by('member-tfa-reset|'.$request->ip()));

        // Donazioni dalla pagina pubblica: 10 al minuto dallo stesso indirizzo, 100 all'ora per associazione.
        RateLimiter::for('donations', static function (Request $request): array {
            $slug = $request->route('slug');

            return [
                Limit::perMinute(10)->by('donation|'.$request->ip()),
                Limit::perHour(100)->by('donation-org|'.(is_string($slug) ? $slug : '')),
            ];
        });

        if ($this->app->runningInConsole()) {
            $this->commands([CheckSumUpPaymentsCommand::class, CheckWalletCertificateCommand::class, WalletRemindersCommand::class, PruneMemberAccessCommand::class, RequeueWebhookEventsCommand::class, RevokeMemberAppCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                // Incassi online (H14): gli eventi del webhook rimasti in coda senza lavoro tornano in coda.
                $schedule->command('saas:payments:requeue-webhooks')->everyFiveMinutes()->withoutOverlapping(10);
                // SumUp: i pagamenti rimasti in attesa si rileggono dal fornitore (chi ha pagato e chiuso la pagina prima del ritorno).
                $schedule->command('saas:sumup:check-pending')->everyFifteenMinutes()->withoutOverlapping(10);
                // Certificato di Apple Wallet della piattaforma: email allo staff a 60, 30, 14 e 7 giorni dalla scadenza (e ogni giorno da scaduto).
                $schedule->command('saas:wallet:check')->dailyAt('07:40')->withoutOverlapping(10);
                // Promemoria dello staff: rinnovo annuale di Apple Developer e prova trimestrale della tessera nel telefono.
                $schedule->command('saas:wallet:reminders')->dailyAt('07:45')->withoutOverlapping(10);
                // Link, codici e sessioni scaduti da 30 giorni: la mattina presto, dopo i lavori della notte e prima
                // che i soci entrino.
                // Chi ha perso l'add-on «App dei soci»: dispositivi delle notifiche e chiavi VAPID cancellati subito.
                $schedule->command('saas:member-app:revoke')->dailyAt('04:52')->withoutOverlapping(60);
                $schedule->command('saas:member-access:prune')->dailyAt('06:13')->withoutOverlapping(30);
            });
        }
    }
}
