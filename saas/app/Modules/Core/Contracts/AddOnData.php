<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * I dati di un add-on per l'associazione corrente, per quando l'add-on viene tolto (decisione del titolare del 2/12/2026,
 * saas/docs/ADDON.md): a fine periodo i dati non si vedono e non si esportano più; restano 12 mesi e poi si cancellano.
 * Se l'add-on torna prima, tutto riappare com'era. Ogni modulo add-on si registra con il tag AddOnData::TAG e lavora
 * dentro l'associazione (OrgContext).
 */
interface AddOnData
{
    public const TAG = 'saas.addon-data';

    /** La funzione (con il suo pacchetto, {@see Feature::package()}) di cui il modulo tiene i dati. */
    public function feature(): Feature;

    /** Quante righe ha l'associazione corrente: per gli avvisi prima della cancellazione. */
    public function count(): int;

    /**
     * Cancella per sempre i dati dell'associazione corrente per questa funzione, file compresi, e restituisce quante righe
     * ha tolto. La chiama solo il lavoro notturno, 12 mesi dopo il ritiro; scrive nel registro chi la chiama. Mai i dati di
     * altri moduli, mai la prima nota: i movimenti contabili restano (obbligo di conservazione).
     */
    public function purge(): int;
}
