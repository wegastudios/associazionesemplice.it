<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Jobs;

use App\Modules\Comunicazioni\Services\SmsService;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Un SMS di una comunicazione: un lavoro per destinatario, con soli identificativi (il numero si ricava all'invio).
 * Se il fornitore dà un errore passeggero il lavoro si rimette in coda dopo l'attesa di SmsRules::retryAfterMinutes.
 */
final class SendBroadcastSms implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $orgId, public readonly string $broadcastId, public readonly string $personId) {}

    public function handle(OrgContext $context): void
    {
        $wait = $context->run($this->orgId, fn (): ?int => app(SmsService::class)->sendOne($this->broadcastId, $this->personId));
        if ($wait !== null) {
            self::dispatch($this->orgId, $this->broadcastId, $this->personId)->delay(now()->addMinutes($wait));
        }
    }

    public function failed(Throwable $e): void
    {
        app(OrgContext::class)->run($this->orgId, fn () => app(SmsService::class)->markFailed($this->broadcastId, $this->personId));
    }
}
