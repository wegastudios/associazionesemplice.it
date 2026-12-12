<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Servizi del catalogo collegati a un sito (decisione di Luca, 10/12/2026) e il loro registro: chi ha acceso o spento cosa,
 * quando, con quali valori e con quale versione del testo di responsabilità. Il registro si scrive e si legge: non si
 * modifica né si cancella a mano (sparisce solo con il sito).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE sites.site_services (
                id           uuid        NOT NULL,
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                site_id      uuid        NOT NULL,
                code         text        NOT NULL CHECK (length(code) BETWEEN 1 AND 40),
                active       boolean     NOT NULL DEFAULT true,
                params       jsonb       NOT NULL DEFAULT '{}'::jsonb,
                created_at   timestamptz NOT NULL DEFAULT now(),
                updated_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, site_id, code),
                FOREIGN KEY (org_id, site_id) REFERENCES sites.sites(org_id, id) ON DELETE CASCADE
            )
        SQL);
        OrgSchema::isolate('sites.site_services');
        OrgSchema::grant('sites.site_services', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE sites.site_service_log (
                id           uuid        NOT NULL,
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                site_id      uuid        NOT NULL,
                code         text        NOT NULL CHECK (length(code) BETWEEN 1 AND 40),
                action       text        NOT NULL CHECK (action IN ('on', 'off')),
                params       jsonb       NOT NULL DEFAULT '{}'::jsonb,
                user_id      uuid,
                ack_version  integer,
                at           timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, site_id) REFERENCES sites.sites(org_id, id) ON DELETE CASCADE
            )
        SQL);
        DB::statement('CREATE INDEX site_service_log_site_idx ON sites.site_service_log (org_id, site_id)');
        OrgSchema::isolate('sites.site_service_log');
        OrgSchema::grant('sites.site_service_log', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE sites.site_service_log');
        DB::statement('DROP TABLE sites.site_services');
    }
};
