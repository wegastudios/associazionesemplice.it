<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Console;

use App\Modules\AreaSoci\Wallet\StaffRecipients;
use App\Modules\AreaSoci\Wallet\WalletReminderNotice;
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
 * Promemoria allo staff su Apple Wallet, una volta al giorno: il rinnovo annuale dell'iscrizione ad Apple Developer
 * (a 60, 30, 14 e 7 giorni, poi ogni giorno finché la data non viene aggiornata) e la prova trimestrale di emissione
 * (la prima settimana di gennaio, aprile, luglio e ottobre). Il rinnovo del certificato «Pass Type ID» lo avvisa
 * saas:wallet:check. Date e responsabile stanno in config/wallet.php; senza data nessun promemoria di rinnovo.
 */
#[AsCommand(name: 'saas:wallet:reminders')]
final class WalletRemindersCommand extends Command
{
    public const STATE_PREFIX = 'saas:wallet:promemoria:';

    protected $signature = 'saas:wallet:reminders';

    protected $description = 'Promemoria allo staff: rinnovo di Apple Developer e prova trimestrale della tessera nel telefono';

    public function handle(Config $config, DatabaseManager $db, Cache $cache): int
    {
        $now = CarbonImmutable::now('UTC');
        $today = $now->format('Y-m-d');
        $renewer = $config->get('wallet.reminders.renewer');
        $renewer = is_string($renewer) && trim($renewer) !== '' ? trim($renewer) : null;

        $date = $config->get('wallet.reminders.developer_renews_on');
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($date)) === 1) {
            $date = trim($date);
            $end = strtotime($date.' 00:00:00 UTC');
            $left = $end === false ? null : (int) floor(($end - strtotime($today.' 00:00:00 UTC')) / 86400);
            if ($left !== null && $left < 0) {
                $this->send($config, $db, $cache, 'rinnovo', 'scaduto|'.$today, new WalletReminderNotice(WalletReminderNotice::OVERDUE, $left, $date, $renewer));
            } elseif ($left !== null) {
                $step = null;
                foreach (CheckWalletCertificateCommand::STAGES as $days) {
                    if ($left <= $days) {
                        $step = $days;
                    }
                }
                if ($step !== null) {
                    $this->send($config, $db, $cache, 'rinnovo', $date.'|'.$step, new WalletReminderNotice(WalletReminderNotice::RENEWAL, $left, $date, $renewer));
                } else {
                    $cache->forget(self::STATE_PREFIX.'rinnovo');
                }
            }
        } else {
            $this->line('Nessuna data di rinnovo di Apple Developer in configurazione: promemoria di rinnovo saltato.');
        }

        // Prova trimestrale: la prima settimana del trimestre (gennaio, aprile, luglio, ottobre).
        $month = (int) $now->format('n');
        if (in_array($month, [1, 4, 7, 10], true) && (int) $now->format('j') <= 7) {
            $this->send($config, $db, $cache, 'prova', $now->format('Y').'-T'.(intdiv($month - 1, 3) + 1), new WalletReminderNotice(WalletReminderNotice::TEST, renewer: $renewer));
        }

        return self::SUCCESS;
    }

    /** Manda l'avviso se per questo promemoria non è già partito per la stessa tappa. */
    private function send(Config $config, DatabaseManager $db, Cache $cache, string $name, string $stage, WalletReminderNotice $notice): void
    {
        if ($cache->get(self::STATE_PREFIX.$name) === $stage) {
            return;
        }
        $recipients = StaffRecipients::emails($config, $db);
        if ($recipients === []) {
            Log::error('Promemoria di Apple Wallet: nessun indirizzo a cui mandare l\'avviso');
            $this->warn('Nessun indirizzo dello staff a cui mandare il promemoria.');

            return;
        }
        try {
            MailQueue::sendNowOrQueue(QueuedMail::notification(Notification::route('mail', $recipients), $notice, MailQueue::URGENT, now()->addHours(MailQueue::BULK_RETRY_HOURS)));
        } catch (Throwable) {
            $this->warn('Promemoria non mandato: la posta non va. Si riprova al prossimo giro.');
            Log::error('Promemoria di Apple Wallet: email non mandata');

            return;
        }
        $cache->forever(self::STATE_PREFIX.$name, $stage);
        $this->line("Promemoria «{$name}» in coda per ".count($recipients).' indirizzi.');
    }
}
