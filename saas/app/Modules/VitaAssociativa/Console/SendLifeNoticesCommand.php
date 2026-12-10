<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Console;

use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use App\Modules\VitaAssociativa\Services\LifeNotices;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Avvisi della vita associativa: votazioni aperte e in chiusura, prestiti scaduti. Un'associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:life-notices:send')]
final class SendLifeNoticesCommand extends Command
{
    protected $signature = 'saas:life-notices:send {--dry-run : Conta gli avvisi senza mandarli}';

    protected $description = 'Manda gli avvisi della vita associativa (votazioni, prestiti scaduti)';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace): int
    {
        $send = $this->option('dry-run') !== true;
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            try {
                $counts = $context->run($orgId, static function () use ($send): ?array {
                    $notices = app(LifeNotices::class);

                    return $notices->enabled() ? $notices->run($send) : null;
                });
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_array($counts)) {
                $this->line($orgId.': '.http_build_query($counts, '', ' '));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
