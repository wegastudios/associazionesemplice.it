<?php

declare(strict_types=1);

namespace App\Modules\Sport\Jobs;

use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\ThrottledMail;
use App\Modules\Sport\Services\CardReminders;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Il promemoria di una tessera dell'ente al socio: un lavoro per destinatario, con i soli identificativi (testo e indirizzo si
 * ricavano all'invio). Posta massiva (MailQueue::BULK) con lo stesso limite dei promemoria dei soci.
 */
final class SendCardReminder implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Errori veri dopo i quali il lavoro si arrende; le attese (tetti, server di posta fermo) non contano. */
    public int $maxExceptions = 3;

    public function __construct(public readonly string $orgId, public readonly string $personId, public readonly string $kind, public readonly string $cardId)
    {
        $this->onQueue(MailQueue::BULK);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ThrottledMail('reminder-mail')];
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
        $context->run($this->orgId, fn () => app(CardReminders::class)->sendQueued($this->personId, $this->kind, $this->cardId));
    }

    /** Se alla fine non parte, si toglie la prenotazione: il giro successivo ci riprova. */
    public function failed(Throwable $e): void
    {
        app(OrgContext::class)->run($this->orgId, fn () => app(CardReminders::class)->releaseClaim($this->personId, $this->kind, $this->cardId));
    }
}
