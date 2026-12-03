<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add-on Sport: lavoro sportivo (rapporti, compensi pagati, compensi percepiti altrove dichiarati dalla persona).
 * Importi in centesimi. Regole di calcolo da far controllare ai consulenti (Rules/SportWorkRules).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.sport_contracts (
                org_id          uuid        NOT NULL REFERENCES app.orgs(id),
                id              uuid        NOT NULL,
                person_id       uuid        NOT NULL,
                kind            text        NOT NULL CHECK (kind IN ('cococo', 'occasional', 'employee', 'self_employed')),
                role            text        NOT NULL CHECK (length(role) BETWEEN 1 AND 30),
                role_detail     text        NOT NULL DEFAULT '' CHECK (length(role_detail) <= 120),
                starts_on       date        NOT NULL,
                ends_on         date,
                fee_note        text        NOT NULL DEFAULT '' CHECK (length(fee_note) <= 255),
                communicated_on date,
                created_at      timestamptz NOT NULL DEFAULT now(),
                updated_at      timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK (ends_on IS NULL OR ends_on >= starts_on)
            )
        SQL);
        DB::statement('CREATE INDEX sport_contracts_person ON app.sport_contracts (org_id, person_id, starts_on DESC)');

        DB::statement(<<<'SQL'
            CREATE TABLE app.sport_payments (
                org_id                 uuid        NOT NULL REFERENCES app.orgs(id),
                id                     uuid        NOT NULL,
                contract_id            uuid        NOT NULL,
                person_id              uuid        NOT NULL,
                paid_on                date        NOT NULL,
                gross_cents            bigint      NOT NULL CHECK (gross_cents > 0),
                prior_cents            bigint      NOT NULL DEFAULT 0 CHECK (prior_cents >= 0),
                taxable_cents          bigint      NOT NULL DEFAULT 0,
                exempt_cents           bigint      NOT NULL DEFAULT 0,
                contribution_base_cents bigint     NOT NULL DEFAULT 0,
                withholding_cents      bigint      NOT NULL DEFAULT 0,
                net_cents              bigint      NOT NULL DEFAULT 0,
                notes                  text        NOT NULL DEFAULT '' CHECK (length(notes) <= 255),
                created_at             timestamptz NOT NULL DEFAULT now(),
                updated_at             timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, contract_id) REFERENCES app.sport_contracts(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX sport_payments_contract ON app.sport_payments (org_id, contract_id)');
        DB::statement('CREATE INDEX sport_payments_person_date ON app.sport_payments (org_id, person_id, paid_on)');

        DB::statement(<<<'SQL'
            CREATE TABLE app.sport_other_income (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                person_id   uuid        NOT NULL,
                year        integer     NOT NULL CHECK (year BETWEEN 2000 AND 2100),
                other_cents bigint      NOT NULL CHECK (other_cents >= 0),
                declared_on date        NOT NULL,
                created_at  timestamptz NOT NULL DEFAULT now(),
                updated_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                UNIQUE (org_id, person_id, year)
            )
        SQL);

        foreach (['app.sport_contracts', 'app.sport_payments', 'app.sport_other_income'] as $table) {
            OrgSchema::isolate($table);
            // DELETE: un compenso o un rapporto inserito per errore si toglie; con la persona eliminata si cancella tutto.
            OrgSchema::grant($table, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.sport_payments');
        DB::statement('DROP TABLE app.sport_other_income');
        DB::statement('DROP TABLE app.sport_contracts');
    }
};
