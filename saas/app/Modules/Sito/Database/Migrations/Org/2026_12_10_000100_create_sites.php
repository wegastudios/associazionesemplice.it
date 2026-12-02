<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Siti dell'associazione (saas/docs/SITI.md): più siti per associazione, ognuno con il suo indirizzo di terzo livello.
 * La specifica in lavorazione sta nel sito; ogni pubblicazione ne salva una copia numerata (versioni, ritorno indietro).
 * Il nome dell'indirizzo è unico in tutta la piattaforma: lo garantisce anche l'indice, oltre al controllo «nome libero».
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE sites.sites (
                org_id                uuid        NOT NULL REFERENCES app.orgs(id),
                id                    uuid        NOT NULL,
                label                 text        NOT NULL CHECK (length(btrim(label)) BETWEEN 1 AND 120),
                subdomain             text        NOT NULL CHECK (subdomain ~ '^[a-z0-9]([a-z0-9-]{0,60}[a-z0-9])?$'),
                subdomain_changed_at  timestamptz,
                custom_domain         text        CHECK (custom_domain ~ '^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$'),
                profile               text        NOT NULL CHECK (profile IN ('aps', 'asd', 'odv')),
                status                text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'offline')),
                draft_spec            jsonb       CHECK (jsonb_typeof(draft_spec) = 'object'),
                published_version_id  uuid,
                created_at            timestamptz NOT NULL DEFAULT now(),
                updated_at            timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id)
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX sites_subdomain ON sites.sites (subdomain)');
        DB::statement('CREATE UNIQUE INDEX sites_custom_domain ON sites.sites (custom_domain) WHERE custom_domain IS NOT NULL');
        OrgSchema::isolate('sites.sites');
        OrgSchema::grant('sites.sites', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE sites.site_versions (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                site_id      uuid        NOT NULL,
                number       integer     NOT NULL CHECK (number >= 1),
                spec         jsonb       NOT NULL CHECK (jsonb_typeof(spec) = 'object'),
                note         text        CHECK (length(note) <= 255),
                created_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, site_id) REFERENCES sites.sites(org_id, id) ON DELETE CASCADE,
                UNIQUE (org_id, site_id, number)
            )
        SQL);
        OrgSchema::isolate('sites.site_versions');
        OrgSchema::grant('sites.site_versions', ['SELECT', 'INSERT', 'DELETE']);
        // Nomi dei siti cancellati: restano bloccati 12 mesi dalla cancellazione.
        DB::statement(<<<'SQL'
            CREATE TABLE sites.released_names (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                subdomain  text        NOT NULL,
                deleted_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, subdomain)
            )
        SQL);
        OrgSchema::isolate('sites.released_names');
        OrgSchema::grant('sites.released_names', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        DB::statement('ALTER TABLE sites.sites ADD FOREIGN KEY (org_id, published_version_id) REFERENCES sites.site_versions(org_id, id)');
        DB::statement('CREATE INDEX sites_published_version ON sites.sites (org_id, published_version_id)');

        DB::statement(<<<'SQL'
            CREATE TABLE sites.site_assets (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                site_id      uuid        NOT NULL,
                path         text        NOT NULL,
                mime         text        NOT NULL,
                bytes        bigint      NOT NULL CHECK (bytes >= 0),
                width        integer,
                height       integer,
                alt          text        CHECK (length(alt) <= 200),
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, site_id) REFERENCES sites.sites(org_id, id) ON DELETE CASCADE
            )
        SQL);
        DB::statement('CREATE INDEX site_assets_site ON sites.site_assets (org_id, site_id)');
        OrgSchema::isolate('sites.site_assets');
        OrgSchema::grant('sites.site_assets', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sites.sites DROP COLUMN published_version_id');
        DB::statement('DROP TABLE sites.released_names');
        DB::statement('DROP TABLE sites.site_assets');
        DB::statement('DROP TABLE sites.site_versions');
        DB::statement('DROP TABLE sites.sites');
    }
};
