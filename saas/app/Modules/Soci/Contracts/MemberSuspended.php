<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Un socio è stato sospeso da solo alla fine dell'anno in attesa di rinnovo. La contabilità chiude il credito della quota
 * non pagata (passo F) con la data $date (ultimo giorno dell'anno in attesa, per competenza).
 */
final readonly class MemberSuspended
{
    public function __construct(
        public string $personId,
        public string $date,
    ) {}
}
