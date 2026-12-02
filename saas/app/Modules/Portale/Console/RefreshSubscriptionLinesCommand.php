<?php

declare(strict_types=1);

namespace App\Modules\Portale\Console;

use App\Modules\Portale\Entitlements\PortalSync;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Ogni notte, per gli abbonamenti v3: ricalcola i diritti dalle righe salvate, così un add-on ritirato o scaduto smette di
 * lavorare il giorno dopo l'ultimo pagato anche se il portale non manda niente; toglie le riserve dei nomi scadute.
 * Nel resoconto solo numeri.
 */
final class RefreshSubscriptionLinesCommand extends Command
{
    protected $signature = 'saas:portal:refresh-lines';

    protected $description = 'Ricalcola i diritti dalle righe degli abbonamenti v3 (add-on ritirati o scaduti)';

    public function handle(PortalSync $sync, DatabaseManager $db): int
    {
        $db->connection('pgsql')->table('core.name_holds')->where('held_until', '<', now())->delete();
        $ids = $db->connection('pgsql')->table('core.org_entitlements')->whereRaw("claims->'subscription'->>'v' = '3'")->pluck('org_id')->all();
        $changed = 0;
        $failed = 0;
        foreach ($ids as $id) {
            if (! is_string($id)) {
                continue;
            }
            try {
                $changed += $sync->refreshLines($id) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }
        $this->info("Abbonamenti v3: {$changed} aggiornati, {$failed} con errori.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
