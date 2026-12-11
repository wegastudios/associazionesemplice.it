<?php

declare(strict_types=1);

namespace App\Modules\Backup\Console;

use App\Modules\Backup\ExternalAlertNotification;
use App\Modules\Backup\ExternalState;
use App\Modules\Backup\ExternalSync;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\QueuedMail;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Ogni ora, dopo i dump: li manda alla copia esterna e cancella là quelli oltre i 30 giorni (decisione del titolare del
 * 4/12/2026). Solo con l'interruttore del server acceso e la copia attivata dal pannello. Se non riesce, un'email
 * all'amministrazione, una sola per guasto, e una quando riparte. Nei log mai credenziali né indirizzi del server.
 */
#[AsCommand(name: 'saas:backup:external')]
final class BackupExternalCommand extends Command
{
    protected $signature = 'saas:backup:external';

    protected $description = 'Manda i dump cifrati alla copia esterna e la pulisce oltre i 30 giorni';

    public function handle(ExternalSync $sync, ExternalState $state, Config $config, DatabaseManager $db): int
    {
        if (! $sync->enabled()) {
            $this->line('Copia esterna non attiva: niente da fare.');

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now();
        try {
            $r = $sync->run($now);
        } catch (Throwable $e) {
            $reason = ExternalState::reason($e);
            $this->error("ERRORE copia esterna: {$reason}");
            Log::warning('Copia esterna dei backup: invio non riuscito', ['motivo' => $reason]);
            $since = $state->failed($now, $reason);
            if (! $state->notified() && $this->notify($config, $db, new ExternalAlertNotification(true, $since, $reason))) {
                $state->markNotified();
            }

            return self::FAILURE;
        }

        $this->line(sprintf('ok copia esterna: %d dump mandati (%d KB), %d cancellati oltre i 30 giorni%s; conteggi d\'uso: %d mesi mandati, %d scaduti cancellati',
            $r['uploaded'], intdiv($r['bytes'], 1024), $r['deleted'], $r['pending'] > 0 ? ", {$r['pending']} al prossimo giro" : '', $r['usage']['uploaded'], $r['usage']['deleted']));
        $since = $state->errorSince();
        $wasNotified = $state->notified();
        $state->succeeded($now);
        if ($since !== null && $wasNotified) {
            $this->notify($config, $db, new ExternalAlertNotification(false, $since));
        }

        return self::SUCCESS;
    }

    private function notify(Config $config, DatabaseManager $db, ExternalAlertNotification $notification): bool
    {
        $recipients = self::recipients($config, $db);
        if ($recipients === []) {
            Log::error('Copia esterna dei backup: nessun indirizzo a cui mandare l\'avviso');

            return true;
        }
        try {
            MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $recipients), $notification, MailQueue::URGENT, now()->addHours(MailQueue::BULK_RETRY_HOURS)));
        } catch (Throwable) {
            $this->warn('Avviso non mandato: la posta non va. Si riprova al prossimo giro.');

            return false;
        }

        return true;
    }

    /**
     * Super amministratori (file d'ambiente e staff attivo), come gli avvisi del servizio chiavi.
     *
     * @return list<string>
     */
    private static function recipients(Config $config, DatabaseManager $db): array
    {
        $configured = $config->get('saas.staff_issuer.super_admins', '');
        $emails = explode(',', is_string($configured) ? $configured : '');
        try {
            foreach ($db->connection('pgsql')->table('core.staff_super_admins as a')->join('core.staff_people as p', 'p.id', '=', 'a.person_id')->where('p.active', true)->pluck('p.email') as $email) {
                if (is_string($email)) {
                    $emails[] = $email;
                }
            }
        } catch (Throwable) {
            // database non raggiungibile: restano gli indirizzi della configurazione
        }

        $clean = [];
        foreach ($emails as $email) {
            $email = mb_strtolower(trim($email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! in_array($email, $clean, true)) {
                $clean[] = $email;
            }
        }

        return $clean;
    }
}
