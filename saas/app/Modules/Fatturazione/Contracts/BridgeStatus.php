<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Contracts;

/** Risposta del ponte sullo stato di un invio. `notice`: testo dell'ultima notifica (per esempio il motivo dello scarto). */
final readonly class BridgeStatus
{
    public function __construct(
        public SdiState $state,
        public ?string $notice = null,
        public ?string $updatedAt = null,
    ) {}
}
