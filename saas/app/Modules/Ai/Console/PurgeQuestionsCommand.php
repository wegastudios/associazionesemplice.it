<?php

declare(strict_types=1);

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Http\Controllers\QuestionsController;
use App\Modules\Ai\Questions\DataQuestions;
use App\Modules\Ai\Services\AiCaps;
use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Cancella le domande sui dati oltre i giorni di conservazione (saas.ai_questions.keep_days) e i conteggi mensili oltre i 12 mesi. Un'associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:ai:purge-questions')]
final class PurgeQuestionsCommand extends Command
{
    protected $signature = 'saas:ai:purge-questions';

    protected $description = 'Cancella le domande sui dati oltre i giorni di conservazione e i conteggi oltre i 12 mesi';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace): int
    {
        $days = QuestionsController::keepDays();
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            try {
                [$questions, $usage] = $context->run($orgId, static fn () => [app(DataQuestions::class)->purge($days), app(AiCaps::class)->purge()]);
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if ($questions + $usage > 0) {
                $this->line("{$orgId}: {$questions} domande e {$usage} conteggi cancellati");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
