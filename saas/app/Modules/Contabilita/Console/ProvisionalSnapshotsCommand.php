<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Contabilita\Fiscal\ProvisionalStatement;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Situazione di fine mese del rendiconto provvisorio (dal plugin, BalanceWatch::snapshot_job): salva i mesi conclusi che
 * mancano, solo dove l'add-on e l'impostazione sono accesi. Una associazione in errore non ferma le altre.
 */
#[AsCommand(name: 'saas:provisional:snapshots')]
final class ProvisionalSnapshotsCommand extends Command
{
    protected $signature = 'saas:provisional:snapshots';

    protected $description = 'Salva la situazione di fine mese del rendiconto provvisorio';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, AddOns $features): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $features->enabled(Feature::ProvisionalStatement, $orgId)) {
                continue;
            }
            try {
                $n = $context->run($orgId, static fn (): int => app(ProvisionalStatement::class)->snapshotJob());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_int($n) && $n > 0) {
                $this->line($orgId.': '.$n);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
