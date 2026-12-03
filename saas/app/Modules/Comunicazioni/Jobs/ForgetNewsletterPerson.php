<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Jobs;

use App\Modules\Comunicazioni\Services\NewsletterService;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Persona anonimizzata: la toglie subito dalla lista del fornitore della newsletter e cancella la sua riga qui, senza
 * aspettare il passaggio notturno (che resta come rete di sicurezza e riprova se il fornitore non rispondeva).
 * Porta solo identificativi: l'indirizzo si legge dalla riga all'ultimo momento.
 */
final class ForgetNewsletterPerson implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $orgId, public readonly string $personId) {}

    public function handle(OrgContext $context): void
    {
        $context->run($this->orgId, fn () => app(NewsletterService::class)->forgetPerson($this->personId));
    }
}
