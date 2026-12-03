<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Partita doppia, fase F2: le scritture che non muovono denaro (crediti e debiti, fatture da ricevere o da emettere,
 * ratei e risconti), scritte a mano o accettate dall'assestamento guidato. Le scritture della prima nota restano
 * ricavate e mai salvate.
 * `gl_entries`: la scrittura; `reverse_next` = si storna da sola il primo giorno dell'anno dopo (assestamento);
 * `proposal` = la chiave della proposta dell'assestamento da cui viene, per non proporla due volte.
 * `gl_entry_lines`: le righe, ognuna o in dare o in avere.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.gl_entries (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL DEFAULT gen_random_uuid(),
                fiscal_year  smallint    NOT NULL,
                entry_date   date        NOT NULL,
                description  text        NOT NULL CHECK (length(description) BETWEEN 1 AND 200),
                template     text        NOT NULL CHECK (template ~ '^[a-z_]{1,30}$'),
                reverse_next boolean     NOT NULL DEFAULT false,
                proposal     text        CHECK (length(proposal) <= 80),
                created_at   timestamptz NOT NULL DEFAULT now(),
                voided_at    timestamptz,
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, fiscal_year) REFERENCES app.fiscal_years(org_id, year)
            )
        SQL);
        DB::statement('CREATE INDEX gl_entries_year ON app.gl_entries (org_id, fiscal_year, entry_date)');
        OrgSchema::isolate('app.gl_entries');
        OrgSchema::grant('app.gl_entries', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.gl_entry_lines (
                org_id       uuid     NOT NULL REFERENCES app.orgs(id),
                entry_id     uuid     NOT NULL,
                line_no      smallint NOT NULL CHECK (line_no BETWEEN 1 AND 50),
                code         text     NOT NULL CHECK (length(code) <= 24),
                debit_cents  bigint   NOT NULL DEFAULT 0 CHECK (debit_cents >= 0 AND debit_cents <= 100000000000),
                credit_cents bigint   NOT NULL DEFAULT 0 CHECK (credit_cents >= 0 AND credit_cents <= 100000000000),
                detail       text     NOT NULL DEFAULT '' CHECK (length(detail) <= 120),
                PRIMARY KEY (org_id, entry_id, line_no),
                FOREIGN KEY (org_id, entry_id) REFERENCES app.gl_entries(org_id, id) ON DELETE CASCADE,
                CHECK ((debit_cents = 0) <> (credit_cents = 0))
            )
        SQL);
        OrgSchema::isolate('app.gl_entry_lines');
        OrgSchema::grant('app.gl_entry_lines', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.gl_entry_lines');
        DB::statement('DROP TABLE app.gl_entries');
    }
};
