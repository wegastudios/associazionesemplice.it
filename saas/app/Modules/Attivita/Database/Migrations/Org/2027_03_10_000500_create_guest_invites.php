<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ospiti da invitare ad associarsi (dal plugin, GuestInvite; confronto del 14/12/2026): all'ingresso di un ospite non socio
 * nasce un avviso per la segreteria, uno per persona, che resta finché qualcuno non lo segna come fatto. Tabella nuova,
 * isolata per associazione; i permessi solo su questa tabella.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.guest_invites (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                person_id   uuid        NOT NULL,
                activity_id uuid        NOT NULL,
                reasons     jsonb       NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(reasons) = 'array'),
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, person_id),
                FOREIGN KEY (org_id, person_id)   REFERENCES app.people(org_id, id) ON DELETE CASCADE,
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id) ON DELETE CASCADE
            )
        SQL);
        DB::statement('CREATE INDEX guest_invites_activity ON app.guest_invites (org_id, activity_id)');
        OrgSchema::isolate('app.guest_invites');
        OrgSchema::grant('app.guest_invites', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.guest_invites');
    }
};
