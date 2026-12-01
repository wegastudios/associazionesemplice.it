<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Allegati dei movimenti di prima nota (dal plugin, Attachments, passo E9a): scontrini e fatture, più file per movimento.
 * Il file è cifrato fuori dal database come i certificati medici (nome del file cifrato). Un allegato non si cancella mai:
 * «togliere» scrive removed_at e removed_by e cancella il file cifrato dal disco (file_path torna vuoto); nome, tipo,
 * dimensione e impronta restano come traccia. Per questo il ruolo dell'applicazione non ha DELETE.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.transaction_attachments (
                org_id         uuid        NOT NULL REFERENCES app.orgs(id),
                id             uuid        NOT NULL,
                transaction_id uuid        NOT NULL,
                file_path      text        CHECK (length(file_path) <= 200),
                file_name_enc  bytea       NOT NULL,
                file_mime      text        NOT NULL CHECK (length(file_mime) <= 100),
                file_size      bigint      NOT NULL CHECK (file_size > 0),
                file_sha256    char(64)    NOT NULL,
                created_by     uuid,
                created_at     timestamptz NOT NULL DEFAULT now(),
                removed_at     timestamptz,
                removed_by     uuid,
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, transaction_id) REFERENCES app.transactions(org_id, id),
                CHECK ((removed_at IS NULL) = (file_path IS NOT NULL))
            )
        SQL);
        DB::statement('CREATE INDEX transaction_attachments_tx ON app.transaction_attachments (org_id, transaction_id, created_at)');
        OrgSchema::isolate('app.transaction_attachments');
        OrgSchema::grant('app.transaction_attachments', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.transaction_attachments');
    }
};
