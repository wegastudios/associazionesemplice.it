<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Crediti\Services\CoinExpiryService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Moneta a fine anno sociale (AssoCrediti): per le associazioni che hanno scelto «la moneta non usata scade», l'email di
 * avviso un mese prima e la scadenza il primo giorno del nuovo anno sociale. Le associazioni con la moneta spenta si
 * saltano; una associazione in errore non ferma le altre.
 */
#[AsCommand(name: 'saas:credits:year-end')]
final class CreditsYearEndCommand extends Command
{
    protected $signature = 'saas:credits:year-end';

    protected $description = 'Moneta a fine anno sociale: avviso un mese prima e scadenza (solo se l\'associazione la sceglie)';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $today = now('Europe/Rome')->toDateString();
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            // Solo le associazioni con la moneta accesa: le altre si saltano.
            if (! $features->enabled(Feature::Credits, $orgId)) {
                continue;
            }
            try {
                $done = $context->run($orgId, static fn (): array => app(CoinExpiryService::class)->run($today));
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (array_sum($done) > 0) {
                $this->line($orgId.': '.http_build_query($done, '', ' '));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
