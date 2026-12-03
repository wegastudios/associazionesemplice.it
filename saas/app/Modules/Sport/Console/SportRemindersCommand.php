<?php

declare(strict_types=1);

namespace App\Modules\Sport\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Sport\Services\ReminderService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Promemoria email di scadenza di affiliazioni e tessere (dal plugin): una volta al giorno, solo dove l'add-on Sport è
 * acceso e l'impostazione è accesa (spenta di partenza). Una associazione in errore non ferma le altre.
 */
#[AsCommand(name: 'saas:sport:reminders')]
final class SportRemindersCommand extends Command
{
    protected $signature = 'saas:sport:reminders';

    protected $description = 'Ricorda alla segreteria le affiliazioni e le tessere in scadenza';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, AddOns $addOns): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $addOns->enabled(Feature::Sport, $orgId)) {
                continue;
            }
            try {
                $n = $context->run($orgId, static fn (): int => app(ReminderService::class)->run());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if ($n > 0) {
                $this->line($orgId.': '.$n);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
