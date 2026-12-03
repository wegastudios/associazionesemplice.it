<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Partita doppia (add-on Contabilità avanzata, fase F1). Le scritture si ricavano dalla prima nota e non si salvano;
 * qui solo il piano dei conti dell'associazione:
 * `gl_subaccounts`: i sottoconti aggiunti sotto un conto di base (codice «conto.n»);
 * `gl_category_accounts`: il conto di ogni categoria della prima nota, quando l'associazione cambia quello di partenza.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.gl_subaccounts (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                code        text        NOT NULL CHECK (code ~ '^(SP|RG)(\.[A-Z0-9]+)+\.[0-9]{1,3}$'),
                parent_code text        NOT NULL CHECK (length(parent_code) <= 20),
                name        text        NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, code)
            )
        SQL);
        OrgSchema::isolate('app.gl_subaccounts');
        OrgSchema::grant('app.gl_subaccounts', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.gl_category_accounts (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                category_id uuid        NOT NULL,
                code        text        NOT NULL CHECK (length(code) <= 24),
                updated_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, category_id),
                FOREIGN KEY (org_id, category_id) REFERENCES app.categories(org_id, id)
            )
        SQL);
        OrgSchema::isolate('app.gl_category_accounts');
        OrgSchema::grant('app.gl_category_accounts', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.gl_category_accounts');
        DB::statement('DROP TABLE app.gl_subaccounts');
    }
};
