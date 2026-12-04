<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * Cancellazione dei dati della fattura elettronica dopo il ritiro del pacchetto (12 mesi, o 10 anni con l'Archivio di legge):
 * solo il lavoro di cancellazione (EInvoiceAddOnData) toglie righe di passaggi e di righe-fattura; l'applicazione non lo fa mai.
 * Le fatture ricevute si cancellano anch'esse da lì. Le impronte (einvoice_digests) restano: sono solo codici di controllo.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrgSchema::grant('app.einvoice_events', ['DELETE']);
        OrgSchema::grant('app.einvoice_entries', ['DELETE']);
        OrgSchema::grant('app.einvoice_inbox', ['DELETE']);
    }

    public function down(): void {}
};
