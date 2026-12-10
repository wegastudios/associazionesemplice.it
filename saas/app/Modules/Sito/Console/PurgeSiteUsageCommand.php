<?php

declare(strict_types=1);

namespace App\Modules\Sito\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Sito\Services\AiQuota;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Cancella i conteggi delle rigenerazioni del sito oltre i 12 mesi. Un'associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:site:purge-usage')]
final class PurgeSiteUsageCommand extends Command
{
    protected $signature = 'saas:site:purge-usage';

    protected $description = 'Cancella i conteggi delle rigenerazioni del sito oltre i 12 mesi';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            try {
                $n = $context->run($orgId, static fn (): int => app(AiQuota::class)->purge());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if ($n > 0) {
                $this->line("{$orgId}: {$n} conteggi cancellati");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
