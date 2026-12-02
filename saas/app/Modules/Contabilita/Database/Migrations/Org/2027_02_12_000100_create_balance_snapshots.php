<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Situazione mensile del rendiconto provvisorio (add-on Fiscale, dal plugin BalanceWatch, tabella balance_snaps): a ogni
 * fine mese entrate e uscite del mese e dall'inizio dell'anno fiscale, con il preventivo di quel momento. Una situazione
 * non si ricalcola: resta com'era quando è stata salvata. «rebuilt» = salvata oltre la prima settimana dopo il mese.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.balance_snapshots (
                org_id                uuid        NOT NULL REFERENCES app.orgs(id),
                id                    uuid        NOT NULL,
                fiscal_year           smallint    NOT NULL CHECK (fiscal_year BETWEEN 2000 AND 2100),
                month                 char(7)     NOT NULL CHECK (month ~ '^[0-9]{4}-(0[1-9]|1[0-2])$'),
                month_income_cents    bigint      NOT NULL,
                month_expense_cents   bigint      NOT NULL,
                ytd_income_cents      bigint      NOT NULL,
                ytd_expense_cents     bigint      NOT NULL,
                planned_income_cents  bigint,
                planned_expense_cents bigint,
                source                text        NOT NULL CHECK (source IN ('monthly', 'rebuilt')),
                created_at            timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, fiscal_year, month)
            )
        SQL);
        OrgSchema::isolate('app.balance_snapshots');
        OrgSchema::grant('app.balance_snapshots', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.balance_snapshots');
    }
};
