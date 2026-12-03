<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registri IVA e liquidazione periodica (add-on Fiscale). I registri si leggono dalla prima nota e non hanno tabelle.
 *
 * `vat_years`: per ogni anno solare la periodicità (mensile o trimestrale) e il credito di partenza, scritto a mano se
 * l'anno prima non è stato liquidato qui.
 * `vat_settlements`: le liquidazioni chiuse, con i numeri di quando sono state chiuse (non si ricalcolano), e il
 * versamento. Si riapre solo l'ultima. `carried_in` e `carried_out`: positivo un credito, negativo un debito rinviato.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.vat_years (
                org_id               uuid        NOT NULL REFERENCES app.orgs(id),
                year                 smallint    NOT NULL CHECK (year BETWEEN 2000 AND 2100),
                regime               text        NOT NULL CHECK (regime IN ('monthly', 'quarterly')),
                opening_credit_cents bigint      NOT NULL DEFAULT 0 CHECK (opening_credit_cents BETWEEN 0 AND 100000000000),
                updated_at           timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, year)
            )
        SQL);
        OrgSchema::isolate('app.vat_years');
        OrgSchema::grant('app.vat_years', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.vat_settlements (
                org_id          uuid        NOT NULL REFERENCES app.orgs(id),
                id              uuid        NOT NULL,
                year            smallint    NOT NULL CHECK (year BETWEEN 2000 AND 2100),
                period          text        NOT NULL CHECK (period ~ '^[0-9]{4}-((0[1-9]|1[0-2])|T[1-4])$'),
                regime          text        NOT NULL CHECK (regime IN ('monthly', 'quarterly')),
                period_from     date        NOT NULL,
                period_to       date        NOT NULL CHECK (period_to >= period_from),
                sales_vat       bigint      NOT NULL,
                fees_vat        bigint      NOT NULL,
                purchases_vat   bigint      NOT NULL,
                carried_in      bigint      NOT NULL,
                interest        bigint      NOT NULL CHECK (interest >= 0),
                payable         bigint      NOT NULL CHECK (payable >= 0),
                carried_out     bigint      NOT NULL,
                due_on          date        NOT NULL,
                paid_on         date,
                closed_by       uuid,
                created_at      timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, year, period),
                FOREIGN KEY (org_id, year) REFERENCES app.vat_years(org_id, year)
            )
        SQL);
        OrgSchema::isolate('app.vat_settlements');
        OrgSchema::grant('app.vat_settlements', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.vat_settlements');
        DB::statement('DROP TABLE app.vat_years');
    }
};
