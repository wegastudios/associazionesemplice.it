<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Contracts;

/** Mesi dei corsi pagati nella moneta interna (vedi Crediti\Services\CourseCoinService). */
interface CourseCoins
{
    /**
     * I mesi che $payerId può pagare in moneta ora (per sé e per le schede che gestisce), con il costo.
     *
     * @param  list<string>  $personIds
     * @return list<array{activity_id: string, activity: string, person_id: string, person: string, month: string, due: int, credits: int}>
     */
    public function payable(array $personIds, string $payerId): array;

    /** Paga il mese in moneta; restituisce le unità spese. @throws CreditError */
    public function pay(string $activityId, string $personId, string $month, string $payerId, ?string $userId): int;
}
