<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mesi dei corsi pagati nella moneta interna (dal plugin, course_credit_payments): per intero, niente misto con gli euro.
 * credits = unità spese, cents = il dovuto del mese che coprono (conta come versato per quel mese). La restituzione
 * (lezione annullata, iscrizione cancellata) li fa scendere; con la restituzione in moneta spenta resta eur_due da
 * restituire in euro dalla segreteria (eur_tx = il movimento di prima nota della restituzione).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.course_coin_payments (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                activity_id  uuid        NOT NULL,
                person_id    uuid        NOT NULL,
                payer_id     uuid        NOT NULL,
                month        char(7)     NOT NULL CHECK (month ~ '^\d{4}-(0[1-9]|1[0-2])$'),
                credits      integer     NOT NULL CHECK (credits BETWEEN 0 AND 100000),
                cents        integer     NOT NULL CHECK (cents >= 0),
                status       text        NOT NULL DEFAULT 'paid' CHECK (status IN ('paid', 'refunded')),
                entry_id     uuid,
                eur_due      integer     NOT NULL DEFAULT 0 CHECK (eur_due >= 0),
                eur_tx       uuid,
                created_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                refunded_at  timestamptz,
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, activity_id, person_id, month),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                FOREIGN KEY (org_id, payer_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX course_coin_payments_person ON app.course_coin_payments (org_id, person_id)');
        DB::statement('CREATE INDEX course_coin_payments_payer ON app.course_coin_payments (org_id, payer_id)');
        OrgSchema::isolate('app.course_coin_payments');
        OrgSchema::grant('app.course_coin_payments', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.course_coin_payments');
    }
};
