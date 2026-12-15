<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/** Che cosa serve ai pagamenti online di una domanda di adesione (la quota si paga prima che esista la scheda). */
interface ApplicationQuota
{
    /**
     * @return array{status: string, person_id: string|null, name: string, email: string, fee_cents: int}|null
     *                                                                                                      status: pending, approved o rejected; null se la domanda non esiste o non è stata confermata
     */
    public function quotaInfo(string $applicationId): ?array;
}
