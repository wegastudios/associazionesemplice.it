<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Destinations;

use App\Modules\CopiaCloud\Models\CloudConnection;

/**
 * Un servizio cloud (Google Drive, OneDrive/SharePoint, Dropbox…). Permessi minimi: vede e scrive solo i file che crea lui.
 * Non ha un metodo per cancellare, apposta: la copia è dell'associazione. Si registra con il tag TAG.
 */
interface CloudDestination
{
    public const TAG = 'saas.cloud-destinations';

    /** Codice del servizio, quello di cloud_connections.provider. */
    public function provider(): string;

    public function label(): string;

    /**
     * Carica il file e restituisce il suo identificativo nel cloud. Se una copia con la stessa chiave c'è già la
     * restituisce senza caricarla di nuovo. Se rinnova il token lo salva nella connessione.
     *
     * @throws CloudException
     */
    public function upload(CloudConnection $connection, CloudFile $file): string;
}
