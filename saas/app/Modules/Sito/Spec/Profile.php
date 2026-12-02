<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/** Profili di partenza per tipo di ente (saas/docs/SITI.md §3.2). Prima versione: APS culturale, ASD, ODV. */
enum Profile: string
{
    case Aps = 'aps';
    case Asd = 'asd';
    case Odv = 'odv';

    /** Pulsante d'azione fisso di partenza. */
    public function defaultAction(): string
    {
        return match ($this) {
            self::Aps => 'Unisciti a noi',
            self::Asd => 'Iscriviti',
            self::Odv => 'Dona',
        };
    }
}
