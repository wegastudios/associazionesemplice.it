<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Staff di un evento (dal plugin, activity_staff): i soci che, oltre al referente, gestiscono un evento con le date
 * dall'area soci (prenotati e ingressi), senza un accesso da operatore. can_cash: può registrare l'ingresso sul posto di
 * chi arriva senza prenotazione. Tabella nuova, isolata per associazione; i permessi solo su questa tabella.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.activity_staff (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                activity_id uuid        NOT NULL,
                person_id   uuid        NOT NULL,
                can_cash    boolean     NOT NULL DEFAULT false,
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, activity_id, person_id),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id) ON DELETE CASCADE,
                FOREIGN KEY (org_id, person_id)   REFERENCES app.people(org_id, id) ON DELETE CASCADE
            )
        SQL);
        DB::statement('CREATE INDEX activity_staff_person ON app.activity_staff (org_id, person_id)');
        OrgSchema::isolate('app.activity_staff');
        OrgSchema::grant('app.activity_staff', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.activity_staff');
    }
};
