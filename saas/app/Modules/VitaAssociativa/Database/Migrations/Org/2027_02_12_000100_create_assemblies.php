<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Assemblee dei soci (dal plugin: assemblies, assembly_attendees, assembly_proxies, minutes): convocazione, presenze,
 * deleghe tra soci e libro dei verbali con numerazione progressiva per tipo e anno. Il verbale si numera una volta sola
 * (unico per tipo, anno e progressivo).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.minutes (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                kind         text        NOT NULL CHECK (kind IN ('assembly', 'board')),
                meeting_date date        NOT NULL,
                place        text        CHECK (length(place) <= 190),
                title        text        NOT NULL CHECK (length(title) BETWEEN 1 AND 190),
                attendees    text        CHECK (length(attendees) <= 5000),
                agenda       text        CHECK (length(agenda) <= 5000),
                body         text        NOT NULL CHECK (length(body) <= 60000),
                approved_on  date,
                number_year  smallint    NOT NULL,
                number_seq   integer     NOT NULL CHECK (number_seq > 0),
                created_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                updated_at   timestamptz NOT NULL DEFAULT now(),
                deleted_at   timestamptz,
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, kind, number_year, number_seq)
            )
        SQL);
        DB::statement('CREATE INDEX minutes_kind_date ON app.minutes (org_id, kind, meeting_date)');
        OrgSchema::isolate('app.minutes');
        OrgSchema::grant('app.minutes', ['SELECT', 'INSERT', 'UPDATE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.assemblies (
                org_id            uuid        NOT NULL REFERENCES app.orgs(id),
                id                uuid        NOT NULL,
                kind              text        NOT NULL DEFAULT 'ordinary' CHECK (kind IN ('ordinary', 'extraordinary')),
                title             text        NOT NULL CHECK (length(title) BETWEEN 1 AND 190),
                first_call_at     timestamptz NOT NULL,
                second_call_at    timestamptz,
                place             text        CHECK (length(place) <= 190),
                agenda            text        CHECK (length(agenda) <= 5000),
                quorum_first      smallint    NOT NULL DEFAULT 50 CHECK (quorum_first BETWEEN 0 AND 100),
                quorum_second     smallint    NOT NULL DEFAULT 0 CHECK (quorum_second BETWEEN 0 AND 100),
                status            text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'convened', 'held', 'cancelled')),
                convened_on       date,
                call_held         smallint    NOT NULL DEFAULT 0 CHECK (call_held BETWEEN 0 AND 2),
                eligible_at_close integer     CHECK (eligible_at_close >= 0),
                minutes_id        uuid,
                created_by        uuid,
                created_at        timestamptz NOT NULL DEFAULT now(),
                updated_at        timestamptz NOT NULL DEFAULT now(),
                deleted_at        timestamptz,
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, minutes_id) REFERENCES app.minutes(org_id, id),
                CHECK (second_call_at IS NULL OR second_call_at > first_call_at),
                CHECK ((status = 'held') = (call_held > 0))
            )
        SQL);
        DB::statement('CREATE INDEX assemblies_first_call ON app.assemblies (org_id, first_call_at)');
        DB::statement('CREATE INDEX assemblies_minutes ON app.assemblies (org_id, minutes_id) WHERE minutes_id IS NOT NULL');
        OrgSchema::isolate('app.assemblies');
        OrgSchema::grant('app.assemblies', ['SELECT', 'INSERT', 'UPDATE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.assembly_attendees (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                assembly_id uuid        NOT NULL,
                person_id   uuid        NOT NULL,
                marked_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, assembly_id, person_id),
                FOREIGN KEY (org_id, assembly_id) REFERENCES app.assemblies(org_id, id),
                FOREIGN KEY (org_id, person_id)   REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX assembly_attendees_person ON app.assembly_attendees (org_id, person_id)');
        OrgSchema::isolate('app.assembly_attendees');
        OrgSchema::grant('app.assembly_attendees', ['SELECT', 'INSERT', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.assembly_proxies (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                assembly_id  uuid        NOT NULL,
                delegator_id uuid        NOT NULL,
                delegate_id  uuid        NOT NULL,
                created_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, assembly_id, delegator_id),
                FOREIGN KEY (org_id, assembly_id)  REFERENCES app.assemblies(org_id, id),
                FOREIGN KEY (org_id, delegator_id) REFERENCES app.people(org_id, id),
                FOREIGN KEY (org_id, delegate_id)  REFERENCES app.people(org_id, id),
                CHECK (delegator_id <> delegate_id)
            )
        SQL);
        DB::statement('CREATE INDEX assembly_proxies_delegator ON app.assembly_proxies (org_id, delegator_id)');
        DB::statement('CREATE INDEX assembly_proxies_delegate ON app.assembly_proxies (org_id, delegate_id)');
        OrgSchema::isolate('app.assembly_proxies');
        OrgSchema::grant('app.assembly_proxies', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.assembly_proxies');
        DB::statement('DROP TABLE app.assembly_attendees');
        DB::statement('DROP TABLE app.assemblies');
        DB::statement('DROP TABLE app.minutes');
    }
};
