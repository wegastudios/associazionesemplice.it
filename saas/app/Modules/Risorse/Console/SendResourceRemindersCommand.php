<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Risorse\Services\ResourceMails;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Promemoria delle prenotazioni delle risorse (come il plugin). Una associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:resource-reminders:send')]
final class SendResourceRemindersCommand extends Command
{
    protected $signature = 'saas:resource-reminders:send {--dry-run : Conta i promemoria senza mandarli}';

    protected $description = 'Manda il promemoria delle prenotazioni delle risorse, alle ore scelte per ogni risorsa';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $dry = $this->option('dry-run') === true;
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $features->enabled(Feature::ResourceMails, $orgId)) {
                continue;
            }
            try {
                $n = $context->run($orgId, static fn (): int => app(ResourceMails::class)->sendReminders($dry));
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if ($n > 0) {
                $this->line("{$orgId}: {$n}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
