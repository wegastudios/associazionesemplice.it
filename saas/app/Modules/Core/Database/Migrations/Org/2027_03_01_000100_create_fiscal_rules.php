<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Regole fiscali scelte dall'associazione (titolare 9/12/2026, «le leggi cambiano»). Una riga per regola e per data
 * da cui vale: si legge la più recente con `valid_from` non dopo il giorno che interessa; senza righe vale il valore di
 * legge di partenza scritto dal modulo (FiscalRuleSet). Chi e quando restano qui e nel registro delle azioni.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.fiscal_rules (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                id         uuid        NOT NULL,
                key        text        NOT NULL CHECK (key ~ '^[a-z0-9_]+(\.[a-z0-9_]+)+$' AND length(key) <= 80),
                valid_from date        NOT NULL CHECK (valid_from BETWEEN DATE '2000-01-01' AND DATE '2100-12-31'),
                value      jsonb       NOT NULL,
                set_by     uuid,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, key, valid_from)
            )
        SQL);
        OrgSchema::isolate('app.fiscal_rules');
        OrgSchema::grant('app.fiscal_rules', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.fiscal_rules');
    }
};
