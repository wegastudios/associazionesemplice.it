<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Contracts;

/**
 * L'addebito dal vivo visto dal socio che inquadra il QR (dal plugin, CreditsFront::pay_page). Vedi
 * Crediti\Services\ChargeService.
 */
interface LiveCharges
{
    /**
     * L'addebito del codice per questo socio, o null se il codice non esiste.
     *
     * @return array{state: string, message: string, amount: string, label: string, balance: string, plural: string, paid_by_me: bool}|null
     */
    public function forMember(string $code, string $personId): ?array;

    /** Il socio conferma: restituisce il messaggio di riuscita. @throws CreditError */
    public function payAsMember(string $code, string $personId): string;
}
