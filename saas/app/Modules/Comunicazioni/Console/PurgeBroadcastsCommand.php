<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Comunicazioni finite: cancella il testo dopo 12 mesi e i destinatari dopo 24 (i totali restano). Un'associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:broadcasts:purge')]
final class PurgeBroadcastsCommand extends Command
{
    protected $signature = 'saas:broadcasts:purge';

    protected $description = 'Comunicazioni a gruppi finite: cancella il testo dopo 12 mesi e i destinatari dopo 24';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            try {
                [$texts, $recipients] = $context->run($orgId, static fn () => [app(BroadcastService::class)->purgeTexts(), app(BroadcastService::class)->purgeRecipients()]);
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if ($texts + $recipients > 0) {
                $this->line("{$orgId}: {$texts} testi e {$recipients} destinatari cancellati");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
