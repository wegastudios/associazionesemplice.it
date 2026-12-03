<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rigenerazioni del sito con l'AI (saas/docs/SITI.md): un contatore mensile per associazione (si azzera ogni mese) e le
 * ricariche a pagamento, che scadono dopo 12 mesi. Si consuma prima il mensile, poi la ricarica più vecchia.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE sites.ai_usage (
                org_id  uuid    NOT NULL REFERENCES app.orgs(id),
                id      uuid    NOT NULL,
                month   date    NOT NULL CHECK (month = date_trunc('month', month)::date),
                used    integer NOT NULL DEFAULT 0 CHECK (used >= 0),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, month)
            )
        SQL);
        OrgSchema::isolate('sites.ai_usage');
        OrgSchema::grant('sites.ai_usage', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE sites.ai_topups (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                credits     integer     NOT NULL CHECK (credits >= 1),
                remaining   integer     NOT NULL CHECK (remaining >= 0 AND remaining <= credits),
                expires_at  timestamptz NOT NULL,
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id)
            )
        SQL);
        OrgSchema::isolate('sites.ai_topups');
        OrgSchema::grant('sites.ai_topups', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }
};
