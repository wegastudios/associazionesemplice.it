<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Cancella l'elenco dei destinatari delle comunicazioni finite da oltre 24 mesi (i totali restano). Un'associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:broadcasts:purge')]
final class PurgeBroadcastsCommand extends Command
{
    protected $signature = 'saas:broadcasts:purge';

    protected $description = 'Cancella i destinatari delle comunicazioni a gruppi finite da oltre 24 mesi';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            try {
                $n = $context->run($orgId, static fn (): int => app(BroadcastService::class)->purgeRecipients());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_int($n) && $n > 0) {
                $this->line("{$orgId}: {$n} destinatari cancellati");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
