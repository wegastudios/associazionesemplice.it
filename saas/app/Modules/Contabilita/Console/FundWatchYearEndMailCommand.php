<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Contabilita\Watch\YearEndCheck;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Promemoria email delle verifiche di fine anno fiscale (dal plugin, YearEndCheck::mail_job, passo E9c): una al giorno al
 * massimo, solo dove l'impostazione è accesa (spenta di partenza). Una associazione in errore non ferma le altre.
 */
#[AsCommand(name: 'saas:fund-watch:yearend-mail')]
final class FundWatchYearEndMailCommand extends Command
{
    protected $signature = 'saas:fund-watch:yearend-mail';

    protected $description = 'Ricorda alla segreteria le discrepanze dei fondi da verificare prima della fine dell\'anno fiscale';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            // Solo le associazioni con le spese ai fondi accese (e quindi i fondi): le altre si saltano.
            if (! $features->enabled(Feature::FundWatch, $orgId)) {
                continue;
            }
            try {
                $n = $context->run($orgId, static fn (): int => app(YearEndCheck::class)->mailJob());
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
