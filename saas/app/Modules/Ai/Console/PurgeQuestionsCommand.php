<?php

declare(strict_types=1);

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Http\Controllers\QuestionsController;
use App\Modules\Ai\Questions\DataQuestions;
use App\Modules\Cifratura\Contracts\OrgBatch;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Cancella le domande sui dati oltre i giorni di conservazione (saas.ai_questions.keep_days). Un'associazione in errore non ferma le altre. */
#[AsCommand(name: 'saas:ai:purge-questions')]
final class PurgeQuestionsCommand extends Command
{
    protected $signature = 'saas:ai:purge-questions';

    protected $description = 'Cancella le domande sui dati oltre i giorni di conservazione';

    public function handle(OrgDirectory $directory, OrgContext $context, OrgBatch $pace): int
    {
        $days = QuestionsController::keepDays();
        $failed = 0;
        foreach ($pace->paced($directory->activeIds()) as $orgId) {
            try {
                $n = $context->run($orgId, static fn (): int => app(DataQuestions::class)->purge($days));
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_int($n) && $n > 0) {
                $this->line("{$orgId}: {$n} domande cancellate");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
