<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fondi alla chiusura di un anno fiscale (passo E4): per ogni fondo quanto accantonato nell'anno, quanto già rimborsato o
 * liberato e il saldo, com'erano alla chiusura. Solo in aggiunta: alla riapertura la versione vigente si segna superata e
 * alla nuova chiusura ne nasce un'altra (come il libro soci e gli importi a favore).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.fund_snapshots (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL,
                fiscal_year   integer     NOT NULL,
                version       integer     NOT NULL CHECK (version >= 1),
                rows          jsonb       NOT NULL,
                created_at    timestamptz NOT NULL DEFAULT now(),
                superseded_at timestamptz,
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, fiscal_year, version),
                FOREIGN KEY (org_id, fiscal_year) REFERENCES app.fiscal_years(org_id, year)
            )
        SQL);
        OrgSchema::isolate('app.fund_snapshots');
        OrgSchema::grant('app.fund_snapshots', ['SELECT', 'INSERT']);
        DB::statement('GRANT UPDATE (superseded_at) ON app.fund_snapshots TO '.OrgSchema::appRole());
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.fund_snapshots');
    }
};
