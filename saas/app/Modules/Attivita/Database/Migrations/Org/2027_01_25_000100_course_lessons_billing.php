<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Corsi a lezioni effettive (dal plugin, passo C4): billing «lessons», il contributo è quello di una lezione.
 *
 * - app.course_months: le lezioni di un mese, fissate al primo di questi momenti (lettura dal giorno 1, primo incasso,
 *   «Ricalcola»); da lì tutti gli iscritti hanno le stesse lezioni e il calendario non le cambia più;
 * - app.course_month_dues: il dovuto di una persona per un mese (prezzo, lezioni, dovuto), fotografato una volta sola: un
 *   cambio di prezzo, di variante o di tipo (ospite, socio) non muove i mesi già fissati.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.activities DROP CONSTRAINT activities_billing_check');
        DB::statement("ALTER TABLE app.activities ADD CONSTRAINT activities_billing_check CHECK (billing IN ('monthly', 'quarterly', 'once', 'lessons'))");
        DB::statement(<<<'SQL'
            CREATE TABLE app.course_months (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                activity_id  uuid        NOT NULL,
                month        char(7)     NOT NULL CHECK (month ~ '^\d{4}-(0[1-9]|1[0-2])$'),
                dates        date[]      NOT NULL,
                source       text        NOT NULL CHECK (source IN ('read', 'payment', 'reminder', 'recalc')),
                fixed_at     timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, activity_id, month),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id)
            )
        SQL);
        OrgSchema::isolate('app.course_months');
        // UPDATE serve anche alla rilettura con il blocco (SELECT … FOR UPDATE).
        OrgSchema::grant('app.course_months', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        DB::statement(<<<'SQL'
            CREATE TABLE app.course_month_dues (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                activity_id  uuid        NOT NULL,
                person_id    uuid        NOT NULL,
                month        char(7)     NOT NULL CHECK (month ~ '^\d{4}-(0[1-9]|1[0-2])$'),
                price_cents  integer     NOT NULL CHECK (price_cents >= 0),
                lessons      smallint    NOT NULL CHECK (lessons >= 0),
                due_cents    integer     NOT NULL CHECK (due_cents >= 0),
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, activity_id, person_id, month),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX course_month_dues_person ON app.course_month_dues (org_id, person_id)');
        OrgSchema::isolate('app.course_month_dues');
        OrgSchema::grant('app.course_month_dues', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.course_month_dues');
        DB::statement('DROP TABLE app.course_months');
        DB::statement("UPDATE app.activities SET billing = 'monthly' WHERE billing = 'lessons'");
        DB::statement('ALTER TABLE app.activities DROP CONSTRAINT activities_billing_check');
        DB::statement("ALTER TABLE app.activities ADD CONSTRAINT activities_billing_check CHECK (billing IN ('monthly', 'quarterly', 'once'))");
    }
};
