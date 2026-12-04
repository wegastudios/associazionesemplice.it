<?php

declare(strict_types=1);

namespace App\Modules\Soci\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Soci\Services\SuspensionService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Sospensione automatica dei soci dopo un anno fiscale in attesa di rinnovo (SuspensionService::autoSuspend), ogni notte,
 * solo dove l'interruttore è acceso; per ogni associazione lavora una volta per anno fiscale finito.
 */
#[AsCommand(name: 'saas:members:auto-suspend')]
final class AutoSuspendCommand extends Command
{
    protected $signature = 'saas:members:auto-suspend {org? : Identificativo dell\'associazione (vuoto = tutte)}';

    protected $description = 'Sospende i soci dopo un anno fiscale in attesa di rinnovo';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $org = $this->argument('org');
        $failed = 0;
        foreach ($pace->paced(is_string($org) ? [$org] : $directory->activeIds()) as $orgId) {
            if (! is_string($orgId) || ! $features->enabled(Feature::MemberSuspension, $orgId)) {
                continue;
            }
            try {
                $n = $context->run($orgId, static fn (): int => app(SuspensionService::class)->autoSuspend());
                if ($n > 0) {
                    $this->line("{$orgId}: {$n} soci sospesi");
                }
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
