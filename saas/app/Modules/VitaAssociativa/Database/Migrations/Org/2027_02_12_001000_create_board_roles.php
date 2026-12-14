<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Cariche del consiglio direttivo (dal plugin, BoardRole): una per persona; un presidente e un vicepresidente. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.board_roles (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                person_id  uuid        NOT NULL,
                role       text        NOT NULL CHECK (role IN ('president', 'vice_president', 'councillor')),
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, person_id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement("CREATE UNIQUE INDEX board_roles_single_seat ON app.board_roles (org_id, role) WHERE role <> 'councillor'");
        OrgSchema::isolate('app.board_roles');
        OrgSchema::grant('app.board_roles', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.board_roles');
    }
};
