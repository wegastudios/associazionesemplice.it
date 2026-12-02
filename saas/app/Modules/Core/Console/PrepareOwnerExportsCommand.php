<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Contracts\OwnerExportFailed;
use App\Modules\Core\Contracts\OwnerExports;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * Copia completa dei dati per il titolare di una o di tutte le associazioni attive (Core\Contracts\OwnerExports): per la
 * chiusura del servizio, con il preavviso (risposta dei consulenti del 2/12/2026). Le copie vanno in coda una dopo
 * l'altra; ogni titolare riceve un'email quando la sua è pronta. Nel resoconto solo numeri, mai nomi o indirizzi.
 */
final class PrepareOwnerExportsCommand extends Command
{
    protected $signature = 'saas:export:owners {--org=* : id delle associazioni} {--all : tutte le associazioni attive} {--days=30 : giorni in cui resta scaricabile}';

    protected $description = 'Prepara la copia completa dei dati per il titolare (una o tutte le associazioni attive)';

    public function handle(OwnerExports $exports, DatabaseManager $db): int
    {
        $ids = array_values(array_filter((array) $this->option('org'), is_string(...)));
        if ($this->option('all') === true) {
            $ids = array_values(array_filter($db->connection('pgsql')->table('core.orgs')->where('status', 'active')->whereNull('deleted_at')
                ->orderBy('created_at')->pluck('id')->all(), is_string(...)));
        }
        if ($ids === []) {
            $this->error('Indica --org=<id> oppure --all.');

            return self::FAILURE;
        }
        $days = (int) $this->option('days');
        if ($days < 1 || $days > OwnerExports::MAX_DAYS) {
            $this->error('--days va da 1 a '.OwnerExports::MAX_DAYS.'.');

            return self::FAILURE;
        }

        $queued = 0;
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $exports->prepareForOwner($id, $days, null);
                $queued++;
            } catch (OwnerExportFailed $e) {
                $failed++;
                $this->warn("{$id}: {$e->getMessage()}");
            }
        }
        $this->info("Copie in coda: {$queued}. Non preparate: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
