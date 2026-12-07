<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Convenzioni per i soci (dal plugin: conventions): sconti e vantaggi di esercenti ed enti partner. Il logo e la
 * pubblicazione sul sito arriveranno con l'archivio dei file e con il sito; l'avviso ai soci con l'area soci.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.conventions (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                name         text        NOT NULL CHECK (length(name) BETWEEN 1 AND 190),
                category     text        NOT NULL DEFAULT '' CHECK (length(category) <= 80),
                benefit      text        NOT NULL CHECK (length(benefit) BETWEEN 1 AND 500),
                terms        text        NOT NULL DEFAULT '' CHECK (length(terms) <= 3000),
                valid_from   date,
                valid_to     date,
                address      text        NOT NULL DEFAULT '' CHECK (length(address) <= 190),
                phone        text        NOT NULL DEFAULT '' CHECK (length(phone) <= 40),
                email        text        NOT NULL DEFAULT '' CHECK (length(email) <= 190),
                website      text        NOT NULL DEFAULT '' CHECK (length(website) <= 255),
                audience     text        NOT NULL DEFAULT 'all' CHECK (audience IN ('all', 'types')),
                types        text        NOT NULL DEFAULT '' CHECK (length(types) <= 120),
                is_public    boolean     NOT NULL DEFAULT false,
                code         text        NOT NULL DEFAULT '' CHECK (length(code) <= 60),
                announced_at timestamptz,
                archived_at  timestamptz,
                created_at   timestamptz NOT NULL DEFAULT now(),
                updated_at   timestamptz NOT NULL DEFAULT now(),
                deleted_at   timestamptz,
                PRIMARY KEY (org_id, id),
                CHECK (valid_from IS NULL OR valid_to IS NULL OR valid_from <= valid_to),
                CHECK ((audience = 'types') = (types <> ''))
            )
        SQL);
        DB::statement('CREATE INDEX conventions_category ON app.conventions (org_id, category, name)');
        OrgSchema::isolate('app.conventions');
        OrgSchema::grant('app.conventions', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.conventions');
    }
};
