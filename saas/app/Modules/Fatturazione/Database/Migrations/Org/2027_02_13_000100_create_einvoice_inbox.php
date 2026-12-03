<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fatture passive (ricevute dal ponte): una riga per file, con l'XML così com'è arrivato e i dati letti per l'elenco
 * (fornitore, numero, data, totale). `bridge_id` è l'identificativo del ponte: scaricare due volte lo stesso file non
 * crea due righe. `status`: new = da guardare, registered = registrata come spesa (`ledger_id`), ignored = messa da parte.
 * Se il file non si legge (per esempio un .p7m firmato) la riga c'è lo stesso, con `parse_error`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.einvoice_inbox (
                org_id            uuid        NOT NULL REFERENCES app.orgs(id),
                id                uuid        NOT NULL,
                bridge_id         text        NOT NULL CHECK (length(bridge_id) <= 120),
                file_name         text        NOT NULL CHECK (length(file_name) <= 200),
                received_at       timestamptz,
                xml               text        NOT NULL,
                doc_type          text        CHECK (length(doc_type) <= 4),
                number            text        CHECK (length(number) <= 40),
                issue_date        date,
                supplier_name     text        CHECK (length(supplier_name) <= 200),
                supplier_vat      text        CHECK (length(supplier_vat) <= 28),
                supplier_tax_code text        CHECK (length(supplier_tax_code) <= 16),
                total_cents       bigint,
                parse_error       text        CHECK (length(parse_error) <= 500),
                status            text        NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'registered', 'ignored')),
                ledger_id         uuid,
                created_at        timestamptz NOT NULL DEFAULT now(),
                updated_at        timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, bridge_id),
                CHECK ((status = 'registered') = (ledger_id IS NOT NULL))
            )
        SQL);
        DB::statement('CREATE INDEX einvoice_inbox_recent ON app.einvoice_inbox (org_id, created_at)');
        OrgSchema::isolate('app.einvoice_inbox');
        OrgSchema::grant('app.einvoice_inbox', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.einvoice_inbox');
    }
};
