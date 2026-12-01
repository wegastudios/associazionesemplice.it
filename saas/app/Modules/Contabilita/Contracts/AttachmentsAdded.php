<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * Evento: a un movimento di prima nota sono stati aggiunti uno o più allegati (nel plugin `asem_attachments_added`, da cui
 * parte l'attribuzione automatica della spesa ai fondi). Arriva dentro la stessa transazione dell'aggiunta, nell'associazione
 * corrente: chi ascolta (il passo E9b) può considerare «documentata» la spesa.
 */
final readonly class AttachmentsAdded
{
    /** @param  list<string>  $attachmentIds */
    public function __construct(
        public string $transactionId,
        public array $attachmentIds = [],
    ) {}
}
