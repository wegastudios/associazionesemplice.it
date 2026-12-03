<?php

declare(strict_types=1);

namespace App\Modules\Core\Jobs;

use App\Modules\Core\Contracts\JobQueues;
use App\Modules\Core\Export\FullExports;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

/**
 * La richiesta «copia completa per tutte le associazioni» della piattaforma (Core\Contracts\OwnerExports::prepareForAll):
 * chiede la copia di ogni associazione attiva, che va in coda per conto suo. Nel lavoro solo l'id della richiesta. Gira
 * una volta sola: un secondo giro troverebbe le copie già in coda e le conterebbe come non preparate.
 */
final class PrepareAllOwnerExports implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $timeout = JobQueues::LONG_TIMEOUT;

    public int $tries = 1;

    public function __construct(public readonly string $batchId)
    {
        $this->onQueue(JobQueues::LONG);
    }

    public function handle(FullExports $exports): void
    {
        $exports->runBatch($this->batchId);
    }

    public function failed(Throwable $e): void
    {
        app(FullExports::class)->batchFailed($this->batchId);
    }
}
