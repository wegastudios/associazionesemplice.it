<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Importi a favore dei corsi a lezioni (dal plugin, course_credits e course_credit_uses, passo C5). Una lezione annullata in
 * un mese già fissato toglie la lezione dal dovuto di ogni iscritto per cui contava: chi aveva già pagato ha la differenza
 * a favore, che si scala dal rinnovo, si restituisce o diventa un recupero. La scadenza si fissa quando l'importo nasce
 * (decisione Q12 dell'Audit): soci fino alla fine del primo mese dell'anno fiscale dopo, ospiti fino all'ultimo giorno
 * dell'anno fiscale della lezione.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.lesson_credits (
                org_id          uuid        NOT NULL REFERENCES app.orgs(id),
                id              uuid        NOT NULL,
                activity_id     uuid        NOT NULL,
                person_id       uuid        NOT NULL,
                month           char(7)     NOT NULL CHECK (month ~ '^\d{4}-(0[1-9]|1[0-2])$'),
                lesson_date     date        NOT NULL,
                cents           integer     NOT NULL CHECK (cents > 0),
                status          text        NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'makeup')),
                makeup_date     date,
                refunded_cents  integer     NOT NULL DEFAULT 0 CHECK (refunded_cents >= 0),
                expired_cents   integer     NOT NULL DEFAULT 0 CHECK (expired_cents >= 0),
                expires_on      date        NOT NULL,
                refund_tx       uuid,
                note            text        CHECK (length(note) <= 190),
                created_at      timestamptz NOT NULL DEFAULT now(),
                closed_at       timestamptz,
                closed_by       uuid,
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, activity_id, person_id, lesson_date),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK ((status = 'makeup') = (makeup_date IS NOT NULL))
            )
        SQL);
        DB::statement('CREATE INDEX lesson_credits_person ON app.lesson_credits (org_id, person_id)');
        DB::statement('CREATE INDEX lesson_credits_expiry ON app.lesson_credits (org_id, expires_on) WHERE closed_at IS NULL');
        OrgSchema::isolate('app.lesson_credits');
        OrgSchema::grant('app.lesson_credits', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.lesson_credit_uses (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                credit_id   uuid        NOT NULL,
                month       char(7)     NOT NULL CHECK (month ~ '^\d{4}-(0[1-9]|1[0-2])$'),
                cents       integer     NOT NULL CHECK (cents > 0),
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, credit_id) REFERENCES app.lesson_credits(org_id, id) ON DELETE CASCADE
            )
        SQL);
        DB::statement('CREATE INDEX lesson_credit_uses_credit ON app.lesson_credit_uses (org_id, credit_id)');
        OrgSchema::isolate('app.lesson_credit_uses');
        OrgSchema::grant('app.lesson_credit_uses', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.lesson_credit_uses');
        DB::statement('DROP TABLE app.lesson_credits');
    }
};
