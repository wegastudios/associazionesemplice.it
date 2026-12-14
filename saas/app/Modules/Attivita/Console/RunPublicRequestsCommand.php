<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Console;

use App\Modules\Attivita\Services\PublicRequestService;
use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Richieste di posto dal sito (come il run() orario del plugin): cancella quelle mai confermate e quelle vecchie, libera i
 * posti non pagati entro il termine. Solo dove l'interruttore è acceso; una associazione in errore non ferma le altre.
 */
#[AsCommand(name: 'saas:public-requests:run')]
final class RunPublicRequestsCommand extends Command
{
    protected $signature = 'saas:public-requests:run {--dry-run : Conta senza cancellare né liberare}';

    protected $description = 'Richieste di posto dal sito: posti non pagati liberati e richieste vecchie cancellate';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $dry = $this->option('dry-run') === true;
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $features->enabled(Feature::PublicRequests, $orgId)) {
                continue;
            }
            try {
                $n = $context->run($orgId, static fn (): array => app(PublicRequestService::class)->run($dry));
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (array_sum($n) > 0) {
                $this->line("{$orgId}: {$n['released']} liberate, {$n['unconfirmed']} mai confermate, {$n['unapproved']} non approvate, {$n['purged']} chiuse cancellate");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
