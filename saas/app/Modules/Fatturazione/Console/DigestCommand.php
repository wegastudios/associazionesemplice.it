<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Fatturazione\Services\DigestService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Registra le impronte dei file da conservare e dice se qualcuno è cambiato. Una associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:einvoice:digest')]
final class DigestCommand extends Command
{
    protected $signature = 'saas:einvoice:digest';

    protected $description = 'Registra le impronte SHA-256 di XML e ricevute SDI e controlla che non siano cambiati';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $features->enabled(Feature::EInvoice, $orgId)) {
                continue;
            }
            try {
                [$new, $bad] = $context->run($orgId, static function (): array {
                    $service = app(DigestService::class);

                    return [$service->capture(), $service->mismatches()];
                });
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if ($bad !== []) {
                $failed++;
                $this->error("{$orgId}: ".count($bad).' file cambiati dopo la registrazione');
            } elseif ($new > 0) {
                $this->line("{$orgId}: {$new} nuove impronte");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
