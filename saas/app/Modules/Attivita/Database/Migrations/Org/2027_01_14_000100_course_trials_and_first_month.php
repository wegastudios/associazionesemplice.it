<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prova gratuita dei corsi e primo mese in proporzione (dal plugin, Trials.php; decisioni del titolare 25-27/11/2026).
 *
 * - activities.trial_days: giorni di prova gratuiti previsti dal corso (0 = nessuna prova, al massimo 30);
 * - activities.first_month: chi si iscrive a mese iniziato paga in proporzione alle lezioni che restano («share») o il mese
 *   intero («full»). Vale solo per il rinnovo mensile. I corsi che esistono già restano «full» (nessun importo cambia); i
 *   corsi nuovi creati dal gestionale partono «share», come nel plugin (la scelta di partenza la dà il modulo);
 * - enrollments.trial_from/left/total: la proporzione del primo mese, fissata all'iscrizione (dal giorno della prova fatta
 *   nel mese, altrimenti dal giorno dell'iscrizione): cambiare dopo il calendario non cambia il dovuto;
 * - app.trials: i giorni di prova registrati dalla segreteria, con la presa visione dell'avviso sull'assicurazione per chi
 *   non è socio (consulente, 27/11/2026: «Chi non è socio non è coperto dall'assicurazione dell'associazione»).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE app.activities ADD COLUMN trial_days smallint NOT NULL DEFAULT 0 CHECK (trial_days BETWEEN 0 AND 30),
            ADD COLUMN first_month text NOT NULL DEFAULT 'full' CHECK (first_month IN ('share', 'full'))");
        DB::statement('ALTER TABLE app.enrollments ADD COLUMN trial_from date, ADD COLUMN trial_left smallint CHECK (trial_left >= 0),
            ADD COLUMN trial_total smallint CHECK (trial_total >= 1),
            ADD CONSTRAINT enrollments_trial_complete CHECK ((trial_from IS NULL) = (trial_left IS NULL) AND (trial_from IS NULL) = (trial_total IS NULL))');
        DB::statement(<<<'SQL'
            CREATE TABLE app.trials (
                org_id            uuid        NOT NULL REFERENCES app.orgs(id),
                id                uuid        NOT NULL,
                activity_id       uuid        NOT NULL,
                person_id         uuid        NOT NULL,
                trial_date        date        NOT NULL,
                insurance_ack_at  timestamptz,
                insurance_ack_by  uuid,
                created_by        uuid,
                created_at        timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, activity_id, person_id, trial_date),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK (insurance_ack_by IS NULL OR insurance_ack_at IS NOT NULL)
            )
        SQL);
        DB::statement('CREATE INDEX trials_person ON app.trials (org_id, person_id, trial_date)');
        DB::statement('CREATE INDEX trials_recent ON app.trials (org_id, trial_date)');
        OrgSchema::isolate('app.trials');
        OrgSchema::grant('app.trials', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.trials');
        DB::statement('ALTER TABLE app.enrollments DROP CONSTRAINT enrollments_trial_complete, DROP COLUMN trial_from, DROP COLUMN trial_left, DROP COLUMN trial_total');
        DB::statement('ALTER TABLE app.activities DROP COLUMN trial_days, DROP COLUMN first_month');
    }
};
