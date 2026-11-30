<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Iscrizione ai corsi per più persone dall'area soci (dal plugin: event_requests con session_id = 0, enrollments.paid_by).
 *
 * - app.enrollment_requests: le richieste di iscrizione che la segreteria approva o rifiuta, una per persona. booked_by è chi
 *   ha chiesto per un'altra persona; group_key unisce le richieste inviate insieme («Approva tutte»);
 * - enrollments.paid_by / paid_by_until: chi ha iscritto un altro socio adulto paga i mesi fino a paid_by_until compreso
 *   (il primo, decisione del titolare 26/11/2026); dopo paga la persona iscritta.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.enrollment_requests (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                activity_id  uuid        NOT NULL,
                person_id    uuid        NOT NULL,
                booked_by    uuid,
                group_key    text        CHECK (group_key ~ '^[a-f0-9]{16}$'),
                status       text        NOT NULL DEFAULT 'waiting' CHECK (status IN ('waiting', 'approved', 'rejected')),
                decided_at   timestamptz,
                decided_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                FOREIGN KEY (org_id, booked_by) REFERENCES app.people(org_id, id),
                CHECK ((status = 'waiting') = (decided_at IS NULL))
            )
        SQL);
        DB::statement("CREATE UNIQUE INDEX enrollment_requests_waiting ON app.enrollment_requests (org_id, activity_id, person_id) WHERE status = 'waiting'");
        DB::statement('CREATE INDEX enrollment_requests_activity ON app.enrollment_requests (org_id, activity_id, status, created_at)');
        DB::statement('CREATE INDEX enrollment_requests_person ON app.enrollment_requests (org_id, person_id)');
        DB::statement('CREATE INDEX enrollment_requests_booked_by ON app.enrollment_requests (org_id, booked_by) WHERE booked_by IS NOT NULL');
        OrgSchema::isolate('app.enrollment_requests');
        OrgSchema::grant('app.enrollment_requests', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement("ALTER TABLE app.enrollments ADD COLUMN paid_by uuid, ADD COLUMN paid_by_until char(7) CHECK (paid_by_until ~ '^\\d{4}-(0[1-9]|1[0-2])$'),
            ADD CONSTRAINT enrollments_paid_by_fk FOREIGN KEY (org_id, paid_by) REFERENCES app.people(org_id, id),
            ADD CONSTRAINT enrollments_paid_by_complete CHECK ((paid_by IS NULL) = (paid_by_until IS NULL))");
        DB::statement('CREATE INDEX enrollments_paid_by ON app.enrollments (org_id, paid_by) WHERE paid_by IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.enrollments DROP CONSTRAINT enrollments_paid_by_complete, DROP COLUMN paid_by, DROP COLUMN paid_by_until');
        DB::statement('DROP TABLE app.enrollment_requests');
    }
};
