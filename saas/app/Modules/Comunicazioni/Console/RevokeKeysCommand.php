<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Comunicazioni\Services\ComunicazioniAddOnData;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Chi non ha più l'add-on Comunicazioni non deve avere da noi le chiavi di Brevo, Twilio o Mailchimp: non servono a
 * nulla e le toglie questo passaggio notturno (scelta del titolare del 3/12/2026), mentre il resto dei dati segue la
 * regola dei 12 mesi. Si tocca solo chi ha un abbonamento letto dal portale (rev > 0) senza il pacchetto: le associazioni
 * senza abbonamento (prova, demo, sviluppo) non si toccano.
 */
#[AsCommand(name: 'saas:communications:revoke-keys')]
final class RevokeKeysCommand extends Command
{
    protected $signature = 'saas:communications:revoke-keys';

    protected $description = 'Toglie le chiavi dei fornitori a chi non ha più l\'add-on Comunicazioni';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Entitlements $entitlements): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            try {
                $rights = $entitlements->for($orgId);
                if ($rights->rev <= 0 || $rights->has(Package::Communications)) {
                    continue;
                }
                $n = $context->run($orgId, static fn (): int => app(ComunicazioniAddOnData::class)->revokeKeys());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_int($n) && $n > 0) {
                $this->line("{$orgId}: chiavi tolte");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
