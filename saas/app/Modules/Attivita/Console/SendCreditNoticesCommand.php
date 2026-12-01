<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Console;

use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Avviso 30 giorni prima che scada un importo a favore di un corso a lezioni (C6). Una associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:course-credits:notify')]
final class SendCreditNoticesCommand extends Command
{
    protected $signature = 'saas:course-credits:notify {--dry-run : Conta gli avvisi senza mandarli}';

    protected $description = 'Avvisa chi ha un importo a favore di un corso in scadenza entro 30 giorni';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace, Features $features): int
    {
        $today = now('Europe/Rome')->toDateString();
        $send = $this->option('dry-run') !== true;
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            // Solo le associazioni con i corsi a lezioni accesi: le altre si saltano.
            if (! $features->enabled(Feature::LessonsBilling, $orgId)) {
                continue;
            }
            try {
                $n = $context->run($orgId, static fn (): int => app(LessonCreditService::class)->expiryNotices($today, $send));
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_int($n) && $n > 0) {
                $this->line($orgId.': '.$n);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
