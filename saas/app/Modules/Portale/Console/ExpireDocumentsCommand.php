<?php

declare(strict_types=1);

namespace App\Modules\Portale\Console;

use App\Modules\Portale\Entitlements\DocumentExpiry;
use Illuminate\Console\Command;

/**
 * Ogni notte: avvisi e cancellazione dei file dei documenti a fine conservazione (DocumentExpiry), solo con
 * `saas.addons.purge_enabled` acceso. Con --dry-run conta e basta, anche a interruttore spento: una riga per ente (id e
 * numeri, nessun nome) e le righe RIEPILOGO con i soli totali.
 */
final class ExpireDocumentsCommand extends Command
{
    protected $signature = 'saas:documents:expire {--dry-run : conta senza avvisare né cancellare}';

    protected $description = 'File dei documenti a fine conservazione: avvisi a 60, 30 e 7 giorni e cancellazione (con l\'interruttore acceso)';

    public function handle(DocumentExpiry $expiry): int
    {
        $dry = $this->option('dry-run') === true;
        if (! $dry && config('saas.addons.purge_enabled') !== true) {
            $this->info('Interruttore spento: nessun avviso e nessuna cancellazione.');

            return self::SUCCESS;
        }
        $r = $expiry->run(dryRun: $dry);
        foreach ($r['lines'] as $line) {
            $this->line($line);
        }
        $mb = number_format($r['bytes'] / 1048576, 1, ',', '');
        $this->line(($dry ? 'RIEPILOGO (prova a vuoto): ' : 'RIEPILOGO: ')."enti {$r['orgs']}; file {$r['documents']}; già scaduti {$r['expired']}; in scadenza entro 60 giorni {$r['soon']}; MB già scaduti {$mb}; di anni mai chiusi {$r['unclosed']}; errori {$r['errors']}");
        if (! $dry) {
            $this->line("RIEPILOGO: avvisi {$r['notified']}; file cancellati {$r['purged']}");
        }

        return $r['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
