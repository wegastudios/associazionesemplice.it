<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Quanti dati ha l'associazione corrente per le funzioni di un modulo: una lettura economica per funzione. Serve
 * all'amministrazione della piattaforma per avvisare, quando spegne una funzione, che i dati restano. I moduli la
 * registrano con il tag FeatureData::TAG; gira dentro l'associazione (OrgContext).
 */
interface FeatureData
{
    public const TAG = 'saas.feature-data';

    /** @return array<string, int> per valore di Feature */
    public function counts(): array;
}
