<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Comunicazioni\Services\NewsletterService;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Allinea ogni notte la lista della newsletter con i consensi. Solo per le associazioni con l'add-on; una in errore non ferma le altre. */
#[AsCommand(name: 'saas:newsletter:sync')]
final class SyncNewsletterCommand extends Command
{
    protected $signature = 'saas:newsletter:sync';

    protected $description = 'Allinea la lista della newsletter (Brevo, Mailchimp) con i consensi delle persone';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, AddOns $addOns): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $addOns->enabled(Feature::Communications, $orgId)) {
                continue;
            }
            try {
                $r = $context->run($orgId, static fn (): ?array => app(NewsletterService::class)->sync());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_array($r)) {
                $this->line("{$orgId}: iscritte {$r['subscribed']}, tolte {$r['removed']}, errori {$r['errors']}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
