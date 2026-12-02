<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Jobs;

use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\ThrottledMail;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Una email di una comunicazione a un gruppo: un lavoro per destinatario. Nel lavoro ci sono solo identificativi:
 * indirizzo e testo si ricavano al momento dell'invio. Posta massiva (MailQueue::BULK): tetti orari, attese e nuovi
 * tentativi li gestisce la coda; se alla fine non parte, il destinatario risulta «non partita».
 */
final class SendBroadcastEmail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Errori veri dopo i quali il lavoro si arrende; le attese (tetti, server di posta fermo) non contano. */
    public int $maxExceptions = 3;

    public function __construct(
        public readonly string $orgId,
        public readonly string $broadcastId,
        public readonly string $personId,
    ) {
        $this->onQueue(MailQueue::BULK);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ThrottledMail];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [300, 900, 3600];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(MailQueue::BULK_RETRY_HOURS);
    }

    public function handle(OrgContext $context): void
    {
        $context->run($this->orgId, fn () => app(BroadcastService::class)->sendOne($this->broadcastId, $this->personId));
    }

    public function failed(Throwable $e): void
    {
        app(OrgContext::class)->run($this->orgId, fn () => app(BroadcastService::class)->markFailed($this->broadcastId, $this->personId));
    }
}
