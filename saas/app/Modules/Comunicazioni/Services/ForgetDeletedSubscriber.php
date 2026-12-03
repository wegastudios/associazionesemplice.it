<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Services;

use App\Modules\Comunicazioni\Jobs\ForgetNewsletterPerson;
use App\Modules\Comunicazioni\Models\NewsletterSync;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\PersonDeleted;

/**
 * Persona eliminata o anonimizzata: se era nella lista della newsletter, si mette in coda subito il lavoro che la toglie dal
 * fornitore e cancella la sua riga. Il lavoro parte a transazione conclusa (se l'eliminazione si annulla, non fa nulla).
 */
final readonly class ForgetDeletedSubscriber
{
    public function __construct(private OrgContext $context) {}

    public function handle(PersonDeleted $event): void
    {
        if (! NewsletterSync::query()->where('person_id', $event->personId)->exists()) {
            return;
        }
        ForgetNewsletterPerson::dispatch($this->context->require()->id, $event->personId)->afterCommit();
    }
}
