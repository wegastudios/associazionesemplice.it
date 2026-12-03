<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Console;

use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Ogni 15 minuti: i pagamenti SumUp «in attesa» da più di 10 minuti (e da meno di 48 ore) si rileggono da SumUp. Chi ha
 * pagato e ha chiuso la pagina prima del ritorno, o se l'avviso di SumUp si è perso, viene registrato lo stesso. Il
 * pagamento si registra una volta sola (settle) e solo se importo e valuta corrispondono.
 */
#[AsCommand(name: 'saas:sumup:check-pending')]
final class CheckSumUpPaymentsCommand extends Command
{
    protected $signature = 'saas:sumup:check-pending';

    protected $description = 'Rilegge da SumUp i pagamenti rimasti in attesa';

    public function handle(OrgDirectory $directory, OrgContext $context): int
    {
        $failed = 0;
        foreach ($directory->activeIds() as $orgId) {
            try {
                $n = $context->run($orgId, static fn (): int => app(OnlinePayments::class)->recheckSumUp());
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("{$orgId}: errore");

                continue;
            }
            if (is_int($n) && $n > 0) {
                $this->line("{$orgId}: {$n} pagamenti riletti");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
