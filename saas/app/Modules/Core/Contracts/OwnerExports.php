<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Copia completa dei dati preparata dalla piattaforma per il titolare di un'associazione (risposta dei consulenti del
 * 2/12/2026: se chiudiamo il servizio, preavviso ed esportazione completa per tutti). È la stessa copia di sicurezza che
 * l'associazione si fa da sola (certificati medici compresi), chiesta a nome del titolare: la scarica solo lui, dal
 * gestionale, con la password, per $days giorni; quando è pronta riceve un'email. Resta nel registro chi l'ha chiesta.
 */
interface OwnerExports
{
    public const MAX_DAYS = 60;

    /**
     * Mette in coda la copia e ne restituisce l'id.
     *
     * @throws OwnerExportFailed senza titolare attivo, o con un'altra copia già in preparazione
     */
    public function prepareForOwner(string $orgId, int $days, ?string $staffId): string;
}
