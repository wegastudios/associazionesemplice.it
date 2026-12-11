<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Console;

use App\Modules\AreaSoci\Wallet\AppleCertificateNotice;
use App\Modules\AreaSoci\Wallet\PlatformAppleCertificate;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\QueuedMail;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Controllo del certificato di Apple Wallet della piattaforma, una volta al giorno: email allo staff (super amministratori)
 * a 60, 30, 14 e 7 giorni dalla scadenza, ogni giorno da scaduto o se non si legge. Una sola email per tappa: se il
 * certificato viene rinnovato (cambia la data) si riparte. Senza certificato configurato non fa nulla (funzione spenta).
 */
#[AsCommand(name: 'saas:wallet:check')]
final class CheckWalletCertificateCommand extends Command
{
    /** Giorni dalla scadenza a cui parte un avviso. */
    public const STAGES = [60, 30, 14, 7];

    public const STATE_KEY = 'saas:wallet:apple:avviso';

    protected $signature = 'saas:wallet:check';

    protected $description = 'Controlla il certificato di Apple Wallet e avvisa lo staff prima della scadenza';

    public function handle(PlatformAppleCertificate $cert, Config $config, DatabaseManager $db, Cache $cache): int
    {
        if (! $cert->configured()) {
            $this->line('Certificato di Apple Wallet non configurato: nulla da controllare.');

            return self::SUCCESS;
        }

        $today = CarbonImmutable::now('UTC')->format('Y-m-d');
        $problem = $cert->problem();
        $expires = (string) $cert->expires();
        $left = $cert->daysLeft();
        if ($problem !== null) {
            $stage = 'problema|'.$today;
            $notice = new AppleCertificateNotice(AppleCertificateNotice::PROBLEM, reason: $problem);
            $this->error('ERRORE: '.$problem);
        } elseif ($left === null) {
            $this->line('Certificato di Apple Wallet letto, ma senza data di scadenza: nulla da fare.');

            return self::SUCCESS;
        } elseif ($left < 0) {
            $stage = 'scaduto|'.$today;
            $notice = new AppleCertificateNotice(AppleCertificateNotice::EXPIRED, $left, $expires);
            $this->error("ERRORE: certificato scaduto il {$expires}.");
        } else {
            $step = null;
            foreach (self::STAGES as $days) {
                if ($left <= $days) {
                    $step = $days;
                }
            }
            if ($step === null) {
                $cache->forget(self::STATE_KEY);
                $this->line("ok: il certificato scade il {$expires} (tra {$left} giorni).");

                return self::SUCCESS;
            }
            $stage = $expires.'|'.$step;
            $notice = new AppleCertificateNotice(AppleCertificateNotice::EXPIRING, $left, $expires);
            $this->warn("Il certificato scade il {$expires} (tra {$left} giorni).");
        }

        if ($cache->get(self::STATE_KEY) === $stage) {
            $this->line('Avviso già mandato per questa tappa.');

            return $problem !== null || $left < 0 ? self::FAILURE : self::SUCCESS;
        }
        if ($this->notify($config, $db, $notice)) {
            $cache->forever(self::STATE_KEY, $stage);
        }

        return $problem !== null || $left < 0 ? self::FAILURE : self::SUCCESS;
    }

    private function notify(Config $config, DatabaseManager $db, AppleCertificateNotice $notice): bool
    {
        $recipients = self::recipients($config, $db);
        if ($recipients === []) {
            Log::error('Certificato di Apple Wallet: nessun indirizzo a cui mandare l\'avviso');
            $this->warn('Nessun indirizzo dello staff a cui mandare l\'avviso.');

            return false;
        }
        try {
            MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $recipients), $notice, MailQueue::URGENT, now()->addHours(MailQueue::BULK_RETRY_HOURS)));
        } catch (Throwable) {
            $this->warn('Avviso non mandato: la posta non va. Si riprova al prossimo giro.');
            Log::error('Certificato di Apple Wallet: avviso per email non mandato');

            return false;
        }
        $this->line('Avviso in coda per '.count($recipients).' indirizzi.');

        return true;
    }

    /**
     * Super amministratori (file d'ambiente e staff attivo), come gli altri avvisi di esercizio.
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
