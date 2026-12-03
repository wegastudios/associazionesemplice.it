<?php

declare(strict_types=1);

namespace App\Modules\Portale\Console;

use App\Modules\Portale\Entitlements\AddOnRetirements;
use Illuminate\Console\Command;

/**
 * Ogni notte: add-on tolti, dati conservati 12 mesi e poi cancellati (AddOnRetirements). Nel resoconto solo numeri.
 * Avvisi e cancellazione solo con `saas.addons.purge_enabled` acceso.
 */
final class RetireAddOnsCommand extends Command
{
    protected $signature = 'saas:addons:retire';

    protected $description = 'Segna gli add-on tolti; con l\'interruttore acceso avvisa a 30 e 7 giorni e cancella i dati dopo 12 mesi';

    public function handle(AddOnRetirements $retirements): int
    {
        $r = $retirements->run();
        $this->info("Add-on tolti: {$r['marked']} segnati, {$r['restored']} tornati, {$r['notified']} avvisi, {$r['purged']} cancellati.");

        return self::SUCCESS;
    }
}
