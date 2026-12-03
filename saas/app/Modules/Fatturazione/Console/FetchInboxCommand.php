<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\Fatturazione\Services\InboxService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Scarica le fatture passive dal ponte per le associazioni con la fattura elettronica accesa. Una in errore non ferma le altre. */
#[AsCommand(name: 'saas:einvoice:fetch')]
final class FetchInboxCommand extends Command
{
    protected $signature = 'saas:einvoice:fetch';

    protected $description = 'Scarica le fatture elettroniche ricevute (passive) dal ponte';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            if (! $features->enabled(Feature::EInvoice, $orgId)) {
                continue;
            }
            try {
                $new = $context->run($orgId, static fn (): int => app(InboxService::class)->fetch());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if ($new > 0) {
                $this->line("{$orgId}: {$new} nuove");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
