<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moderazione dei siti (lettura e azioni dello staff, fuori dall'RLS delle associazioni): l'indice dei siti pubblicati, le
 * sospensioni (di un sito o di tutti i siti di un'associazione, con motivo) e le segnalazioni dei contenuti.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.published_sites (
                site_id      uuid        PRIMARY KEY,
                org_id       uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                subdomain    text        NOT NULL,
                published_at timestamptz NOT NULL DEFAULT now()
            )
        SQL);
        DB::statement('CREATE INDEX published_sites_org ON core.published_sites (org_id)');
        OrgSchema::grant('core.published_sites', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE core.site_suspensions (
                id           uuid        PRIMARY KEY,
                org_id       uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                site_id      uuid,
                reason       text        NOT NULL CHECK (length(btrim(reason)) BETWEEN 1 AND 500),
                suspended_at timestamptz NOT NULL DEFAULT now(),
                resumed_at   timestamptz
            )
        SQL);
        // Una sola sospensione attiva per sito (site_id vuoto = tutti i siti dell'associazione).
        DB::statement("CREATE UNIQUE INDEX site_suspensions_active ON core.site_suspensions (org_id, COALESCE(site_id, '00000000-0000-0000-0000-000000000000'::uuid)) WHERE resumed_at IS NULL");
        OrgSchema::grant('core.site_suspensions', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE core.site_reports (
                id          uuid        PRIMARY KEY,
                org_id      uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                site_id     uuid        NOT NULL,
                url         text        NOT NULL,
                title       text        NOT NULL,
                note        text        NOT NULL,
                reported_at timestamptz NOT NULL DEFAULT now(),
                handled_at  timestamptz
            )
        SQL);
        DB::statement('CREATE INDEX site_reports_site ON core.site_reports (site_id) WHERE handled_at IS NULL');
        OrgSchema::grant('core.site_reports', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.site_reports');
        DB::statement('DROP TABLE core.site_suspensions');
        DB::statement('DROP TABLE core.published_sites');
    }
};
