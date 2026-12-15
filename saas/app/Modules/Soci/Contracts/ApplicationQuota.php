<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/** Che cosa serve ai pagamenti online di una domanda di adesione (la quota si paga prima che esista la scheda). */
interface ApplicationQuota
{
    /** Impostazione che accende la quota pagata online con la domanda (spenta di partenza). */
    public const PAY_ONLINE = 'soci.applications_pay';

    /**
     * Lo stato è pending, approved o rejected; null se la domanda non esiste o non è stata confermata.
     *
     * @return array{status: string, person_id: string|null, name: string, email: string, fee_cents: int}|null
     */
    public function quotaInfo(string $applicationId): ?array;
}
