<?php

declare(strict_types=1);

namespace App\Modules\Soci\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Soci\Services\CertificateRetention;
use App\Modules\Soci\Services\PersonDeletion;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Lavoro notturno di «elimina persona» (dal plugin, Privacy::anonymize_deleted_job e CertificateRetention::purge), una
 * associazione alla volta: anonimizza le persone eliminate ma non ancora anonime (al massimo 50 per notte) e cancella i
 * certificati medici arrivati al loro giorno (sostituiti o scaduti). Solo per le associazioni con la funzione accesa
 * (Feature::PersonDelete); le altre si saltano. Una associazione in errore non ferma le altre.
 */
#[AsCommand(name: 'saas:people:purge')]
final class PurgePeopleCommand extends Command
{
    protected $signature = 'saas:people:purge';

    protected $description = 'Anonimizza le persone eliminate e cancella i certificati medici non più da conservare';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $features->enabled(Feature::PersonDelete, $orgId)) {
                continue;
            }
            try {
                $counts = $context->run($orgId, static fn (): array => [
                    'people' => app(PersonDeletion::class)->anonymizeDeleted(),
                    'certificates' => app(CertificateRetention::class)->purge(now()->toDateString()),
                ]);
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if ($counts['people'] > 0 || $counts['certificates'] > 0) {
                $this->line($orgId.': '.http_build_query($counts, '', ' '));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
