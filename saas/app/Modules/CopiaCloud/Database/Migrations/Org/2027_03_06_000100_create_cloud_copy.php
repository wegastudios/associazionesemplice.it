<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Copia dei documenti nel cloud dell'associazione (docs/COPIA_CLOUD.md): il cloud collegato, con il token cifrato, e il
 * registro di cosa è già stato copiato. Tabelle nuove, permessi standard.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.cloud_connections (
                org_id            uuid        NOT NULL REFERENCES app.orgs(id),
                id                uuid        NOT NULL,
                provider          text        NOT NULL CHECK (provider ~ '^[a-z_]{2,20}$'),
                state             text        NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'reconnect', 'full')),
                token_enc         bytea,
                include_sensitive boolean     NOT NULL DEFAULT false,
                last_run_at       timestamptz,
                created_at        timestamptz NOT NULL DEFAULT now(),
                updated_at        timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id)
            )
        SQL);
        OrgSchema::isolate('app.cloud_connections');
        OrgSchema::grant('app.cloud_connections', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.cloud_copies (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL,
                connection_id uuid        NOT NULL,
                source        text        NOT NULL CHECK (source ~ '^[a-z_]{2,40}$'),
                document_id   text        NOT NULL CHECK (length(document_id) BETWEEN 1 AND 64),
                sha256        char(64)    NOT NULL,
                remote_ref    text,
                copied_at     timestamptz,
                attempts      integer     NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                next_try_at   timestamptz,
                created_at    timestamptz NOT NULL DEFAULT now(),
                updated_at    timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, connection_id, source, document_id),
                FOREIGN KEY (org_id, connection_id) REFERENCES app.cloud_connections(org_id, id)
            )
        SQL);
        OrgSchema::isolate('app.cloud_copies');
        OrgSchema::grant('app.cloud_copies', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS app.cloud_copies');
        DB::statement('DROP TABLE IF EXISTS app.cloud_connections');
    }
};
