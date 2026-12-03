<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Regime della L. 398/1991 (add-on Fiscale). I proventi si leggono dalla prima nota; qui solo:
 * `l398_categories`: le voci d'entrata commerciali con il tipo di provento (generale, sponsorizzazione, diritti radio-TV);
 * `l398_years`: per anno solare le plusvalenze scritte a mano (per la stima del reddito) e i versamenti dei trimestri.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.l398_categories (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                category_id uuid        NOT NULL,
                kind        text        NOT NULL CHECK (kind IN ('general', 'sponsorship', 'broadcast')),
                updated_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, category_id),
                FOREIGN KEY (org_id, category_id) REFERENCES app.categories(org_id, id)
            )
        SQL);
        OrgSchema::isolate('app.l398_categories');
        OrgSchema::grant('app.l398_categories', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.l398_years (
                org_id              uuid        NOT NULL REFERENCES app.orgs(id),
                year                smallint    NOT NULL CHECK (year BETWEEN 2000 AND 2100),
                capital_gains_cents bigint      NOT NULL DEFAULT 0 CHECK (capital_gains_cents BETWEEN 0 AND 100000000000),
                q1_paid_on          date,
                q2_paid_on          date,
                q3_paid_on          date,
                q4_paid_on          date,
                updated_at          timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, year)
            )
        SQL);
        OrgSchema::isolate('app.l398_years');
        OrgSchema::grant('app.l398_years', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.l398_years');
        DB::statement('DROP TABLE app.l398_categories');
    }
};
