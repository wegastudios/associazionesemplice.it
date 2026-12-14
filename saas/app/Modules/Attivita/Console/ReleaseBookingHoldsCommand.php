<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Console;

use App\Modules\Attivita\Services\BookingHolds;
use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Libera i posti non pagati entro le ore dell'evento (come il plugin). Una associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:booking-holds:release')]
final class ReleaseBookingHoldsCommand extends Command
{
    protected $signature = 'saas:booking-holds:release {--dry-run : Conta i posti senza liberarli}';

    protected $description = 'Libera i posti prenotati e non pagati entro le ore scelte per l\'evento';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $dry = $this->option('dry-run') === true;
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $features->enabled(Feature::BookingHolds, $orgId)) {
                continue;
            }
            try {
                $n = $context->run($orgId, static fn (): int => app(BookingHolds::class)->release($dry));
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
