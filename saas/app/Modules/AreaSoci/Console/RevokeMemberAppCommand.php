<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Console;

use App\Modules\AreaSoci\Services\MemberAppAddOnData;
use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Chi non ha più l'add-on «App dei soci» non deve avere da noi i dispositivi delle notifiche né le chiavi VAPID: si
 * cancellano subito, in questo passaggio notturno. Si tocca solo chi ha un abbonamento letto dal portale (rev > 0) senza
 * il pacchetto: prova, demo e sviluppo non si toccano.
 */
#[AsCommand(name: 'saas:member-app:revoke')]
final class RevokeMemberAppCommand extends Command
{
    protected $signature = 'saas:member-app:revoke';

    protected $description = 'Cancella dispositivi push e chiavi a chi non ha più l\'add-on App dei soci';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Entitlements $entitlements): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            try {
                $rights = $entitlements->for($orgId);
                if ($rights->rev <= 0 || $rights->has(Package::MemberApp)) {
                    continue;
                }
                $n = $context->run($orgId, static fn (): int => app(MemberAppAddOnData::class)->revokeNow());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_int($n) && $n > 0) {
                $this->line("{$orgId}: dispositivi e chiavi cancellati");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
