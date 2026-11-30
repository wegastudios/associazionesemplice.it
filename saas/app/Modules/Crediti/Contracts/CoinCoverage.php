<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Contracts;

/** Quanto del dovuto dei mesi di un corso è coperto da pagamenti nella moneta interna (per lo stato dei contributi). */
interface CoinCoverage
{
    /** @return array<string, array<string, int>> persona => mese (aaaa-mm) => centesimi coperti */
    public function coveredCents(string $activityId): array;
}
