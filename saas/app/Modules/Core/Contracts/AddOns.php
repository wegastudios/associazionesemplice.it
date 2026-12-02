<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Il controllo unico degli add-on (piano del 2/12/2026, saas/docs/ADDON.md). Una funzione lavora per un'associazione se:
 *  1. il suo interruttore è acceso per lei ({@see Features}: rilascio, per associazione o globale);
 *  2. e, se la funzione appartiene a un pacchetto ({@see Feature::package()}), l'associazione l'ha comprato, oppure
 *     l'interruttore è «acceso anche fuori piano» (associazione di prova, demo).
 * I moduli chiedono solo questo: niente controlli propri su piani o pacchetti. Nelle rotte: il middleware `addon:<valore>`.
 */
interface AddOns
{
    /** La funzione lavora per l'associazione $orgId; senza, per quella corrente. */
    public function enabled(Feature $feature, ?string $orgId = null): bool;
}
