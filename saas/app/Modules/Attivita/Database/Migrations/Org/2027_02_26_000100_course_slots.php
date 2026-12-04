<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Corsi a turni (piano turni del 4/12/2026, PR 5; come il plugin 1.4.0, course_slots):
 *
 * - activities.slot_book: «fixed» turno fisso scelto all'iscrizione, «weekly» turno da prenotare lezione per lezione (PR 6);
 *   slot_seats: posti per turno quando slot_mode è «seats» (con «single» un turno è di una persona o di un gruppo).
 * - enrollment_requests.slot: il turno fisso chiesto dall'area soci («4|10:30»), assegnato all'approvazione se è ancora libero.
 * - app.course_slots: i turni fissi degli iscritti (weekday e from_date, fino a until_date) e, con la PR 6, le prenotazioni
 *   del turno di una lezione (lesson_date). Una riga tolta non si cancella: voided_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.activities
                ADD COLUMN slot_book text CHECK (slot_book IN ('fixed', 'weekly')),
                ADD COLUMN slot_seats smallint NOT NULL DEFAULT 1 CHECK (slot_seats BETWEEN 1 AND 500)
        SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE app.enrollment_requests
                ADD COLUMN slot text CHECK (slot ~ '^[1-7]\|([01]\d|2[0-3]):[0-5]\d$')
        SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE app.course_slots (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                activity_id  uuid        NOT NULL,
                person_id    uuid        NOT NULL,
                weekday      smallint    NOT NULL DEFAULT 0 CHECK (weekday BETWEEN 0 AND 7),
                lesson_date  date,
                slot_start   char(5)     NOT NULL CHECK (slot_start ~ '^([01]\d|2[0-3]):[0-5]\d$'),
                from_date    date,
                until_date   date,
                group_key    text        CHECK (group_key ~ '^[a-f0-9]{16}$'),
                booked_by    uuid,
                voided_at    timestamptz,
                created_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK ((weekday > 0) = (from_date IS NOT NULL)),
                CHECK ((weekday > 0) = (lesson_date IS NULL)),
                CHECK (until_date IS NULL OR (from_date IS NOT NULL AND until_date >= from_date))
            )
        SQL);
        DB::statement('CREATE INDEX course_slots_fixed ON app.course_slots (org_id, activity_id, weekday, slot_start) WHERE voided_at IS NULL AND weekday > 0');
        DB::statement('CREATE INDEX course_slots_lesson ON app.course_slots (org_id, activity_id, lesson_date) WHERE voided_at IS NULL AND lesson_date IS NOT NULL');
        DB::statement('CREATE INDEX course_slots_person ON app.course_slots (org_id, person_id)');
        OrgSchema::isolate('app.course_slots');
        OrgSchema::grant('app.course_slots', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.course_slots');
        DB::statement('ALTER TABLE app.enrollment_requests DROP COLUMN slot');
        DB::statement('ALTER TABLE app.activities DROP COLUMN slot_seats, DROP COLUMN slot_book');
    }
};
