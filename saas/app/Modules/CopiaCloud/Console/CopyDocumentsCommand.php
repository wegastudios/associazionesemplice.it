<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\CopiaCloud\Services\CloudCopier;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Ogni ora: copia i documenti nuovi nel cloud delle associazioni che l'hanno collegato. Nel resoconto solo numeri. */
#[AsCommand(name: 'saas:cloud:copy')]
final class CopyDocumentsCommand extends Command
{
    protected $signature = 'saas:cloud:copy';

    protected $description = 'Copia i documenti nuovi nel cloud collegato dall\'associazione';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, AddOns $addOns): int
    {
        $orgs = 0;
        $copied = 0;
        $failed = 0;
        $errors = 0;
        $enabled = array_filter($directory->activeIds(), static fn (string $id): bool => $addOns->enabled(Feature::CloudCopy, $id));
        foreach ($pace->paced($enabled) as $orgId) {
            $orgs++;
            try {
                $r = $context->run($orgId, static fn (): array => app(CloudCopier::class)->run());
                $copied += $r['copied'];
                $failed += $r['failed'];
            } catch (Throwable $e) {
                $errors++;
                report($e);
            }
        }
        $this->line("RIEPILOGO: enti {$orgs}; documenti copiati {$copied}; da riprovare {$failed}; errori {$errors}");

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
