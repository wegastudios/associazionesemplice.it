<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Contracts;

/**
 * Ponte verso lo SDI. Il gestionale parla solo con questo contratto: non conosce il fornitore dell'intermediazione né le
 * sue credenziali (un solo account nostro, un sotto-conto per ogni associazione, gestiti dal portale).
 * L'implementazione vera chiama il ponte del portale con chiamate firmate; per le prove c'è `FakeSdiBridge`.
 */
interface SdiBridge
{
    /**
     * Consegna al ponte il file XML di una fattura già validata. Restituisce l'identificativo dell'invio.
     *
     * @throws SdiBridgeError se il ponte non è raggiungibile o rifiuta il file (nessun invio è partito)
     */
    public function send(string $orgId, string $fileName, string $xml): string;

    /**
     * Stato attuale di un invio, con l'ultima notifica dello SDI.
     *
     * @throws SdiBridgeError
     */
    public function status(string $orgId, string $bridgeId): BridgeStatus;

    /**
     * Fatture passive arrivate dopo `$after` (identificativo dell'ultima già scaricata; null = dall'inizio).
     *
     * @return list<IncomingInvoice>
     *
     * @throws SdiBridgeError
     */
    public function incoming(string $orgId, ?string $after): array;
}
