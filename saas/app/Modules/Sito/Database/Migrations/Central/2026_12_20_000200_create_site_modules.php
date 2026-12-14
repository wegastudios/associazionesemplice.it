<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moduli script personalizzati dei siti (decisione di Luca, 10/12/2026): l'ente li prepara, lo staff li approva o rifiuta.
 * Stanno fuori dall'RLS delle associazioni (lo staff li deve leggere): ogni lettura per un'associazione filtra per org_id.
 * Il registro tiene chi, quando e l'impronta del contenuto, si scrive e si legge soltanto.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.site_modules (
                id           uuid        PRIMARY KEY,
                org_id       uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                site_id      uuid        NOT NULL,
                name         text        NOT NULL CHECK (length(btrim(name)) BETWEEN 1 AND 80),
                category     text        NOT NULL CHECK (category IN ('functional', 'statistics', 'marketing')),
                code         text        NOT NULL CHECK (octet_length(code) <= 20480),
                sources      jsonb       NOT NULL DEFAULT '[]'::jsonb,
                hosts        jsonb       NOT NULL DEFAULT '[]'::jsonb,
                status       text        NOT NULL CHECK (status IN ('pending', 'approved', 'rejected', 'withdrawn', 'replaced')),
                active       boolean     NOT NULL DEFAULT false,
                hash         text        NOT NULL,
                replaces_id  uuid,
                request_uuid uuid        NOT NULL,
                submitted_by uuid        NOT NULL,
                submitted_at timestamptz NOT NULL DEFAULT now(),
                decided_by   uuid,
                decided_at   timestamptz,
                reason       text
            )
        SQL);
        DB::statement('CREATE INDEX site_modules_site ON core.site_modules (org_id, site_id)');
        DB::statement("CREATE INDEX site_modules_pending ON core.site_modules (submitted_at) WHERE status = 'pending'");
        OrgSchema::grant('core.site_modules', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE core.site_module_log (
                id         uuid        PRIMARY KEY,
                org_id     uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                site_id    uuid        NOT NULL,
                module_id  uuid        NOT NULL,
                action     text        NOT NULL,
                hash       text        NOT NULL,
                user_id    uuid,
                by_staff   boolean     NOT NULL DEFAULT false,
                ack_version integer,
                at         timestamptz NOT NULL DEFAULT now()
            )
        SQL);
        DB::statement('CREATE INDEX site_module_log_site ON core.site_module_log (org_id, site_id)');
        OrgSchema::grant('core.site_module_log', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.site_module_log');
        DB::statement('DROP TABLE core.site_modules');
    }
};
