<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Votazioni e sondaggi dei soci (dal plugin: polls, poll_options, poll_voters, poll_votes). Un voto per persona, garantito
 * dal database (unico per votazione e persona). Nel voto segreto si registra chi ha votato (poll_voters) ma non cosa:
 * poll_votes resta vuota e l'unica traccia della scelta è il contatore dell'opzione, senza legame con la persona.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.polls (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                kind         text        NOT NULL DEFAULT 'vote' CHECK (kind IN ('vote', 'poll')),
                title        text        NOT NULL CHECK (length(title) BETWEEN 1 AND 190),
                question     text        CHECK (length(question) <= 3000),
                opens_at     timestamptz NOT NULL,
                closes_at    timestamptz NOT NULL,
                multiple     boolean     NOT NULL DEFAULT false,
                max_choices  smallint    NOT NULL DEFAULT 0 CHECK (max_choices BETWEEN 0 AND 20),
                secret       boolean     NOT NULL DEFAULT false,
                show_results boolean     NOT NULL DEFAULT false,
                notify       boolean     NOT NULL DEFAULT false,
                audience     text        NOT NULL DEFAULT 'members' CHECK (audience IN ('members', 'activity')),
                activity_id  uuid,
                created_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                updated_at   timestamptz NOT NULL DEFAULT now(),
                deleted_at   timestamptz,
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                CHECK (closes_at > opens_at),
                CHECK ((audience = 'activity') = (activity_id IS NOT NULL))
            )
        SQL);
        DB::statement('CREATE INDEX polls_opens ON app.polls (org_id, opens_at)');
        DB::statement('CREATE INDEX polls_activity ON app.polls (org_id, activity_id) WHERE activity_id IS NOT NULL');
        OrgSchema::isolate('app.polls');
        OrgSchema::grant('app.polls', ['SELECT', 'INSERT', 'UPDATE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.poll_options (
                org_id     uuid    NOT NULL REFERENCES app.orgs(id),
                id         uuid    NOT NULL,
                poll_id    uuid    NOT NULL,
                label      text    NOT NULL CHECK (length(label) BETWEEN 1 AND 190),
                sort_order integer NOT NULL DEFAULT 0,
                votes      integer NOT NULL DEFAULT 0 CHECK (votes >= 0),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, poll_id) REFERENCES app.polls(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX poll_options_poll ON app.poll_options (org_id, poll_id, sort_order)');
        OrgSchema::isolate('app.poll_options');
        OrgSchema::grant('app.poll_options', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.poll_voters (
                org_id    uuid        NOT NULL REFERENCES app.orgs(id),
                id        uuid        NOT NULL,
                poll_id   uuid        NOT NULL,
                person_id uuid        NOT NULL,
                voted_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, poll_id, person_id),
                FOREIGN KEY (org_id, poll_id)   REFERENCES app.polls(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX poll_voters_person ON app.poll_voters (org_id, person_id)');
        OrgSchema::isolate('app.poll_voters');
        OrgSchema::grant('app.poll_voters', ['SELECT', 'INSERT']);

        // Solo per il voto palese: nel segreto la tabella non riceve righe.
        DB::statement(<<<'SQL'
            CREATE TABLE app.poll_votes (
                org_id    uuid NOT NULL REFERENCES app.orgs(id),
                id        uuid NOT NULL,
                poll_id   uuid NOT NULL,
                option_id uuid NOT NULL,
                person_id uuid NOT NULL,
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, poll_id, option_id, person_id),
                FOREIGN KEY (org_id, poll_id)   REFERENCES app.polls(org_id, id),
                FOREIGN KEY (org_id, option_id) REFERENCES app.poll_options(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX poll_votes_poll ON app.poll_votes (org_id, poll_id, option_id)');
        DB::statement('CREATE INDEX poll_votes_person ON app.poll_votes (org_id, person_id)');
        DB::statement('CREATE INDEX poll_votes_option ON app.poll_votes (org_id, option_id)');
        OrgSchema::isolate('app.poll_votes');
        OrgSchema::grant('app.poll_votes', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.poll_votes');
        DB::statement('DROP TABLE app.poll_voters');
        DB::statement('DROP TABLE app.poll_options');
        DB::statement('DROP TABLE app.polls');
    }
};
