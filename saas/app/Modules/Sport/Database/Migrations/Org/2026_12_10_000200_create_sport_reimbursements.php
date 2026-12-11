<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add-on Sport: registro dei rimborsi forfettari ai volontari sportivi (data, evento, delibera, importo in centesimi).
 * Resta fuori dai calcoli del lavoro sportivo finché i consulenti non dicono se concorrono alla soglia dei 15.000 €.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.sport_reimbursements (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                person_id    uuid        NOT NULL,
                paid_on      date        NOT NULL,
                event_name   text        NOT NULL CHECK (length(event_name) BETWEEN 1 AND 120),
                resolution   text        NOT NULL DEFAULT '' CHECK (length(resolution) <= 120),
                amount_cents bigint      NOT NULL CHECK (amount_cents > 0),
                notes        text        NOT NULL DEFAULT '' CHECK (length(notes) <= 255),
                created_at   timestamptz NOT NULL DEFAULT now(),
                updated_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX sport_reimbursements_person_date ON app.sport_reimbursements (org_id, person_id, paid_on)');
        OrgSchema::isolate('app.sport_reimbursements');
        // DELETE: un rimborso inserito per errore si toglie; con la persona eliminata si cancella tutto.
        OrgSchema::grant('app.sport_reimbursements', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.sport_reimbursements');
    }
};
