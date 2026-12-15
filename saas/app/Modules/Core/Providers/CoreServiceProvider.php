<?php

declare(strict_types=1);

namespace App\Modules\Core\Providers;

use App\Modules\Core\Access\EmployeeCounter;
use App\Modules\Core\Auth\HostSessionGuard;
use App\Modules\Core\Console\CreateOrgCommand;
use App\Modules\Core\Console\DatabaseEmptyCommand;
use App\Modules\Core\Console\DatabaseGrantsCopyCommand;
use App\Modules\Core\Console\DatabaseNarrowPortalCommand;
use App\Modules\Core\Console\DatabasePublicSchemaCommand;
use App\Modules\Core\Console\DatabaseRevokeGroupCommand;
use App\Modules\Core\Console\DemoCheckEnvCommand;
use App\Modules\Core\Console\DemoResetCommand;
use App\Modules\Core\Console\HealthCommand;
use App\Modules\Core\Console\InviteOperatorCommand;
use App\Modules\Core\Console\MigrateAllCommand;
use App\Modules\Core\Console\NightCommand;
use App\Modules\Core\Console\PrepareOwnerExportsCommand;
use App\Modules\Core\Console\PurgeTmpCommand;
use App\Modules\Core\Console\ResetUserTwoFactorCommand;
use App\Modules\Core\Console\SelfTestPurgeCommand;
use App\Modules\Core\Console\WebRefreshCommand;
use App\Modules\Core\Contracts\DatabaseNames;
use App\Modules\Core\Contracts\DataExport;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\JobQueues;
use App\Modules\Core\Contracts\MailLog;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Core\Contracts\OrgPurger;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\OrgTexts;
use App\Modules\Core\Contracts\OwnerExports;
use App\Modules\Core\Contracts\PersonDataFile;
use App\Modules\Core\Contracts\PlatformSettingsStore;
use App\Modules\Core\Contracts\StaffCount;
use App\Modules\Core\Database\DatabaseRegistry;
use App\Modules\Core\Demo\DemoMailGuard;
use App\Modules\Core\Demo\DemoSchedule;
use App\Modules\Core\Export\CoreDataExport;
use App\Modules\Core\Export\FullExports;
use App\Modules\Core\Export\PersonDataExporter;
use App\Modules\Core\Http\Middleware\ResolveProxyClient;
use App\Modules\Core\Mail\PrimaryMailer;
use App\Modules\Core\Menu\TextsMenu;
use App\Modules\Core\Org\DatabaseOrgContext;
use App\Modules\Core\Org\DatabaseOrgDirectory;
use App\Modules\Core\Org\DatabaseOrgPurger;
use App\Modules\Core\Org\DefaultFiscalRules;
use App\Modules\Core\Org\OrgFeatures;
use App\Modules\Core\Org\OrgFiscalRules;
use App\Modules\Core\Platform\PlatformConfig;
use App\Modules\Core\Platform\PlatformSettings;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CoreDataExport::class], DataExport::TAG);
        $this->app->bind(PersonDataFile::class, PersonDataExporter::class);
        $this->app->singleton(DatabaseRegistry::class);
        $this->app->singleton(DatabaseNames::class, DatabaseRegistry::class);
        $this->app->singleton(OrgDirectory::class, DatabaseOrgDirectory::class);
        $this->app->singleton(OrgPurger::class, DatabaseOrgPurger::class);
        $this->app->singleton(PlatformSettingsStore::class, PlatformSettings::class);
        // Regole fiscali (principio del titolare 9/12/2026): i valori di legge dei moduli (raccolti una volta) e le scelte
        // dell'ente con «valido dal», lette una volta per associazione e svuotate come gli interruttori (boot).
        $this->app->singleton(DefaultFiscalRules::class);
        $this->app->singleton(OrgFiscalRules::class);
        $this->app->alias(OrgFiscalRules::class, FiscalRules::class);
        // Comandi e code (cron, lavoratore delle code) hanno per tutto il processo i tempi massimi delle operazioni lunghe.
        $this->app->singleton(OrgContext::class, fn (): DatabaseOrgContext => new DatabaseOrgContext(
            $this->app->make(DatabaseManager::class), $this->app->make(DatabaseRegistry::class),
            long: $this->app->runningInConsole() && ! $this->app->runningUnitTests(),
        ));
        $this->app->scoped(OrgSettings::class);
        // Interruttori per associazione: una sola istanza (anche i servizi che la tengono vedono la stessa), svuotata a ogni
        // richiesta, lavoro in coda e comando (boot): un cambio dal pannello vale dalla richiesta o dal lavoro dopo.
        $this->app->singleton(OrgFeatures::class);
        $this->app->alias(OrgFeatures::class, Features::class);
        // Testi personalizzati: una lettura per associazione, solo a interruttore acceso, svuotata come gli interruttori.
        $this->app->singleton(OrgTexts::class);
        $this->app->tag([TextsMenu::class], MenuSection::TAG);
        $this->app->bind(StaffCount::class, EmployeeCounter::class);
        $this->app->bind(OwnerExports::class, FullExports::class);
    }

    public function boot(): void
    {
        $flush = function (): void {
            $this->app->make(OrgFeatures::class)->flush();
            // Solo se già creato: crearlo qui chiederebbe il registro delle azioni (e le sue chiavi) a ogni comando.
            if ($this->app->resolved(OrgFiscalRules::class)) {
                $this->app->make(OrgFiscalRules::class)->flush();
            }
            if ($this->app->resolved(OrgTexts::class)) {
                $this->app->make(OrgTexts::class)->flush();
            }
        };
        Event::listen(RequestHandled::class, $flush);
        Event::listen(JobProcessing::class, $flush);
        Event::listen(JobProcessed::class, $flush);
        Event::listen(CommandStarting::class, $flush);
        // Guardia «web» con il cookie «ricordami» col prefisso __Host- (HostCookies): stessa costruzione di quella di Laravel
        // (AuthManager::createSessionDriver), cambia solo il nome del cookie.
        Auth::extend('host-session', function (Container $app, string $name, array $config): HostSessionGuard {
            $provider = Auth::createUserProvider(is_string($config['provider'] ?? null) ? $config['provider'] : null);
            $guard = new HostSessionGuard(
                $name,
                $provider ?? throw new RuntimeException('Provider utenti mancante per la guardia '.$name),
                $app->make(Session::class),
                rehashOnLogin: config('hashing.rehash_on_login', true) === true,
                timeboxDuration: is_int($timebox = config('auth.timebox_duration', 200000)) ? $timebox : 200000,
                hashKey: is_string($key = config('app.key')) ? $key : '',
            );
            $guard->setCookieJar($app->make(QueueingFactory::class));
            $guard->setDispatcher($app->make(Dispatcher::class));
            // Come in Laravel: la richiesta di adesso, e ogni volta che l'applicazione ne imposta una nuova.
            $request = $app->refresh('request', $guard, 'setRequest');
            if ($request instanceof Request) {
                $guard->setRequest($request);
            }
            if (isset($config['remember']) && is_numeric($config['remember'])) {
                $guard->setRememberDuration((int) $config['remember']);
            }

            return $guard;
        });

        // Dietro il proxy del portale: con il segreto condiviso (SAAS_PROXY_SECRET) l'indirizzo del visitatore lo legge
        // ResolveProxyClient e nessun indirizzo è «fidato». Senza segreto valgono ancora gli indirizzi di SAAS_TRUSTED_PROXIES
        // (vuoto = nessuno; «*» non è accettato; l'host inoltrato non si legge mai: gli indirizzi sono quelli configurati).
        $secret = config('saas.proxy_secret');
        $proxies = config('saas.trusted_proxies');
        if (! (is_string($secret) && strlen($secret) >= ResolveProxyClient::MIN_LENGTH) && is_string($proxies) && $proxies !== '') {
            $list = array_values(array_filter(array_map('trim', explode(',', $proxies)), static fn (string $p): bool => $p !== '' && $p !== '*' && $p !== '0.0.0.0/0'));
            if ($list !== []) {
                TrustProxies::at($list);
                TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
            }
        }

        // Impostazioni della piattaforma (posta, backup, servizio chiavi, cache) al posto del file d'ambiente, con i ripieghi.
        // Nei test no: ogni applicazione di prova aprirebbe una connessione in più (i test la chiamano da sé).
        if (! $this->app->runningUnitTests()) {
            $this->app->make(PlatformConfig::class)->apply();
        }
        // Nella demo nessuna posta esce: ogni mailer diventa «log», dopo le impostazioni della piattaforma.
        DemoMailGuard::enforce();

        // Email e slug senza distinzione tra maiuscole e minuscole: $table->addColumn('citext', 'email').
        PostgresGrammar::macro('typeCitext', fn (): string => 'citext');

        // Ogni lavoro in coda parte e finisce senza associazione: la imposta il lavoro stesso
        // (RunInOrgContext), così il lavoro precedente non lascia nulla al successivo.
        // Un lavoro «sync» gira dentro la richiesta (o il comando) che lo ha lanciato, con la sua associazione: non si azzera.
        $reset = function (JobProcessing|JobProcessed|JobFailed $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }
            $this->app->make(OrgContext::class)->leave();
        };
        // Query oltre la soglia (config saas.slow_query_ms): una riga nel log con il testo e i tempi, mai i valori (dati dei soci).
        DB::listen(static function (QueryExecuted $query): void {
            $limit = config('saas.slow_query_ms');
            if (is_int($limit) && $limit > 0 && $query->time >= $limit) {
                Log::warning('Query lenta', ['ms' => (int) round($query->time), 'connection' => $query->connectionName, 'sql' => mb_substr($query->sql, 0, 1000)]);
            }
        });

        Event::listen(JobProcessing::class, $reset);
        Event::listen(JobProcessed::class, $reset);
        Event::listen(JobFailed::class, $reset);

        // Ogni messaggio partito consuma la quota del suo mailer, un invio per destinatario: anche gli invii diretti (fuori
        // dalla coda) e i messaggi a più destinatari, così il limite orario dell'account non si supera senza saperlo.
        Event::listen(static function (MessageSent $event): void {
            $mailer = $event->data['mailer'] ?? null;
            MailQueue::sent(count($event->sent->getSymfonySentMessage()->getEnvelope()->getRecipients()), is_string($mailer) && $mailer !== '' ? $mailer : null);
            foreach ($event->message->getTo() as $address) {
                MailLog::record($address->getAddress(), (string) $event->message->getSubject(), true);
            }
        });

        // Trasporto del servizio di invio principale: sempre cifrato (TLS implicito o STARTTLS obbligatorio).
        $this->callAfterResolving('mail.manager', static function (MailManager $mail): void {
            $mail->extend(PrimaryMailer::NAME, PrimaryMailer::transport(...));
        });

        if ($this->app->runningInConsole()) {
            // Nella demo girano solo i lavori interni (DemoSchedule): a lavori tutti registrati, gli altri si spengono.
            if (DemoScale::restricted()) {
                $this->app->booted(static function (Application $app): void {
                    DemoSchedule::restrict($app->make(Schedule::class));
                });
            }
            $this->commands([MigrateAllCommand::class, DatabaseEmptyCommand::class, DatabaseRevokeGroupCommand::class, DatabasePublicSchemaCommand::class, DatabaseGrantsCopyCommand::class, DatabaseNarrowPortalCommand::class, CreateOrgCommand::class, InviteOperatorCommand::class, HealthCommand::class, DemoResetCommand::class, DemoCheckEnvCommand::class, SelfTestPurgeCommand::class, PurgeTmpCommand::class, ResetUserTwoFactorCommand::class, NightCommand::class, WebRefreshCommand::class, PrepareOwnerExportsCommand::class]);

            // Code su Postgres: lavoratori a giro di cron, che si fermano quando la coda è vuota o dopo 50 secondi (sul
            // server non ci sono processi sempre attivi). Code per tipo di lavoro e quanti lavoratori: JobQueues.
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                foreach (JobQueues::workers() as $worker) {
                    $event = $schedule->command($worker['command'])->everyMinute()->withoutOverlapping($worker['mutex_minutes'])->runInBackground();
                    // Il lavoratore dei lunghi quasi sempre non avrebbe nulla da fare: un processo PHP in meno al minuto.
                    $queue = $worker['only_if_queued'];
                    if ($queue !== null) {
                        $event->when(static function () use ($queue): bool {
                            $connection = config('queue.connections.database.connection');
                            $table = config('queue.connections.database.table');

                            return config('queue.default') !== 'database' || DB::connection(is_string($connection) && $connection !== '' ? $connection : null)
                                ->table(is_string($table) && $table !== '' ? $table : 'core.jobs')->where('queue', $queue)->exists();
                        });
                    }
                }
                // Controlli notturni in sequenza (H36): ricevute, registro, saldi e, la domenica, archivi. Prima ognuno aveva
                // il suo orario e la domenica si accavallavano. Il mutex dura quanto la notte, mai oltre le 05:11 dei backup.
                $schedule->command('saas:night')->dailyAt('02:23')->withoutOverlapping(180);
                $schedule->command('queue:prune-failed --hours=168')->dailyAt('05:47');
                // File di lavoro rimasti da richieste interrotte (copie, archivi, ricevute): via quelli di più di un'ora.
                $schedule->command('saas:tmp:purge --minutes=60')->everyFifteenMinutes()->withoutOverlapping(10);
                if (DemoScale::active()) {
                    $schedule->command('saas:demo:reset')->dailyAt('03:30')->withoutOverlapping(30);
                }
            });
        }
    }
}
