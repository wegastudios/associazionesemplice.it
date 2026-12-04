<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Console;

use App\Modules\Attivita\Services\ActivityReminders;
use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Promemoria «domani» di eventi e lezioni con il turno (piano turni, PR 7). Una associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:activity-reminders:send')]
final class SendActivityRemindersCommand extends Command
{
    protected $signature = 'saas:activity-reminders:send {--dry-run : Conta i promemoria senza mandarli}';

    protected $description = 'Manda il promemoria del giorno prima per le date prenotate e i turni delle lezioni';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $today = now('Europe/Rome')->toDateString();
        $send = $this->option('dry-run') !== true;
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            // Per ora solo con l'interruttore dei turni: le altre associazioni si saltano.
            if (! $features->enabled(Feature::Shifts, $orgId)) {
                continue;
            }
            try {
                $counts = $context->run($orgId, static function () use ($today, $send): ?array {
                    $reminders = app(ActivityReminders::class);

                    return $reminders->enabled() ? $reminders->run($today, $send) : null;
                });
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_array($counts)) {
                $this->line($orgId.': '.http_build_query($counts, '', ' '));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
