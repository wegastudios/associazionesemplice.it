<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Archivio documenti (dal plugin: documents): statuto, regolamenti, verbali firmati, moduli. Il file sta cifrato fuori
 * dal database (Cifratura\Contracts\EncryptedFiles); qui restano titolo, categoria, visibilità e i dati del file.
 * Togliere un documento cancella il file e lascia la riga con deleted_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.documents (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                title       text        NOT NULL CHECK (length(title) BETWEEN 1 AND 190),
                category    text        NOT NULL DEFAULT '' CHECK (length(category) <= 80),
                doc_date    date,
                visibility  text        NOT NULL DEFAULT 'staff' CHECK (visibility IN ('staff', 'members', 'public')),
                description text        NOT NULL DEFAULT '' CHECK (length(description) <= 255),
                file_path   text        CHECK (length(file_path) <= 200),
                file_name   text        NOT NULL CHECK (length(file_name) <= 190),
                file_mime   text        NOT NULL CHECK (length(file_mime) <= 100),
                file_size   bigint      NOT NULL CHECK (file_size > 0),
                file_sha256 char(64)    NOT NULL,
                uploaded_by uuid,
                created_at  timestamptz NOT NULL DEFAULT now(),
                updated_at  timestamptz NOT NULL DEFAULT now(),
                deleted_at  timestamptz,
                PRIMARY KEY (org_id, id),
                CHECK ((deleted_at IS NULL) = (file_path IS NOT NULL))
            )
        SQL);
        DB::statement('CREATE INDEX documents_category ON app.documents (org_id, category, doc_date DESC)');
        OrgSchema::isolate('app.documents');
        OrgSchema::grant('app.documents', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.documents');
    }
};
