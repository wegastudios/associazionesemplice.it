<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Console;

use App\Modules\Attivita\Services\CourseDueReminders;
use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Promemoria della mensilità dei corsi non pagata (come il plugin). Una associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:course-dues:send')]
final class SendCourseDueRemindersCommand extends Command
{
    protected $signature = 'saas:course-dues:send {--dry-run : Conta i promemoria senza mandarli}';

    protected $description = 'Dopo l\'ultima lezione del mese ricorda la mensilità del mese dopo a chi non l\'ha ancora pagata';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $today = now('Europe/Rome')->toDateString();
        $send = $this->option('dry-run') !== true;
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $features->enabled(Feature::CourseDues, $orgId)) {
                continue;
            }
            try {
                $count = $context->run($orgId, static function () use ($today, $send): ?int {
                    $reminders = app(CourseDueReminders::class);

                    return $reminders->enabled() ? $reminders->run($today, $send) : null;
                });
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_int($count)) {
                $this->line($orgId.': dues='.$count);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
