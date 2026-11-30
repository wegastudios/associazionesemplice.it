<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Importi a favore, passo C6: l'avviso dei 30 giorni prima della scadenza parte una volta sola per riga (`notified_at`);
 * alla chiusura di un anno fiscale gli importi ancora aperti si fotografano (Q13), solo in aggiunta come il libro soci:
 * alla riapertura la versione vigente si segna superata e alla nuova chiusura ne nasce un'altra. Solo identificativi e
 * importi, nessun nome.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.lesson_credits ADD COLUMN notified_at timestamptz');
        DB::statement(<<<'SQL'
            CREATE TABLE app.lesson_credit_snapshots (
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
        OrgSchema::isolate('app.lesson_credit_snapshots');
        OrgSchema::grant('app.lesson_credit_snapshots', ['SELECT', 'INSERT']);
        DB::statement('GRANT UPDATE (superseded_at) ON app.lesson_credit_snapshots TO '.OrgSchema::appRole());
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.lesson_credit_snapshots');
        DB::statement('ALTER TABLE app.lesson_credits DROP COLUMN notified_at');
    }
};
