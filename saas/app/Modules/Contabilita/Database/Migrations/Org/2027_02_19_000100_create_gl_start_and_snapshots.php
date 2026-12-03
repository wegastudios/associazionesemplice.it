<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Partita doppia, fase F4.
 * `gl_start_lines`: lo stato patrimoniale di partenza scritto dall'associazione per il primo anno della partita doppia
 * (crediti, debiti, fondi, patrimonio); cassa, banca e beni del registro vengono già dal gestionale.
 * `gl_year_snapshots`: la fotografia delle scritture di un anno fiscale chiuso, come le altre fotografie
 * (statement_snapshots): alla riapertura diventa superata e resta.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.gl_start_lines (
                org_id       uuid     NOT NULL REFERENCES app.orgs(id),
                line_no      smallint NOT NULL CHECK (line_no BETWEEN 1 AND 200),
                code         text     NOT NULL CHECK (length(code) <= 24),
                debit_cents  bigint   NOT NULL DEFAULT 0 CHECK (debit_cents >= 0 AND debit_cents <= 100000000000),
                credit_cents bigint   NOT NULL DEFAULT 0 CHECK (credit_cents >= 0 AND credit_cents <= 100000000000),
                detail       text     NOT NULL DEFAULT '' CHECK (length(detail) <= 120),
                PRIMARY KEY (org_id, line_no),
                CHECK ((debit_cents = 0) <> (credit_cents = 0))
            )
        SQL);
        OrgSchema::isolate('app.gl_start_lines');
        OrgSchema::grant('app.gl_start_lines', ['SELECT', 'INSERT', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.gl_year_snapshots (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL DEFAULT gen_random_uuid(),
                fiscal_year   smallint    NOT NULL,
                version       integer     NOT NULL CHECK (version >= 1),
                payload       jsonb       NOT NULL,
                created_at    timestamptz NOT NULL DEFAULT now(),
                superseded_at timestamptz,
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, fiscal_year, version),
                FOREIGN KEY (org_id, fiscal_year) REFERENCES app.fiscal_years(org_id, year)
            )
        SQL);
        OrgSchema::isolate('app.gl_year_snapshots');
        OrgSchema::grant('app.gl_year_snapshots', ['SELECT', 'INSERT', 'DELETE']);
        DB::statement('GRANT UPDATE (superseded_at) ON app.gl_year_snapshots TO '.OrgSchema::appRole());
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.gl_year_snapshots');
        DB::statement('DROP TABLE app.gl_start_lines');
    }
};
