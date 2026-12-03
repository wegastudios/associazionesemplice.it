<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Attestati di partecipazione (dal Pro 1.3.29 del plugin): impostazioni per attività (acceso, firme, soglia di presenze,
 * testo proprio) e attestati rilasciati, con numero progressivo per anno; stessa attività, persona e periodo = stesso numero.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.attestato_settings (
                org_id           uuid     NOT NULL REFERENCES app.orgs(id),
                activity_id      uuid     NOT NULL,
                enabled          boolean  NOT NULL DEFAULT false,
                signers          text     NOT NULL DEFAULT 'president' CHECK (signers IN ('president', 'staff', 'both')),
                signer_person_id uuid,
                min_pct          smallint NOT NULL DEFAULT 75 CHECK (min_pct BETWEEN 0 AND 100),
                custom_text      text     CHECK (length(custom_text) <= 1500),
                updated_at       timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, activity_id),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, signer_person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX attestato_settings_signer ON app.attestato_settings (org_id, signer_person_id) WHERE signer_person_id IS NOT NULL');
        OrgSchema::isolate('app.attestato_settings');
        OrgSchema::grant('app.attestato_settings', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.attestati (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                activity_id  uuid        NOT NULL,
                person_id    uuid        NOT NULL,
                period_from  date        NOT NULL,
                period_to    date        NOT NULL,
                year         smallint    NOT NULL,
                numero       integer     NOT NULL CHECK (numero > 0),
                issued_on    date        NOT NULL,
                issued_by    uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, year, numero),
                UNIQUE (org_id, activity_id, person_id, period_from, period_to),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK (period_to >= period_from)
            )
        SQL);
        DB::statement('CREATE INDEX attestati_person ON app.attestati (org_id, person_id)');
        OrgSchema::isolate('app.attestati');
        OrgSchema::grant('app.attestati', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.attestati');
        DB::statement('DROP TABLE app.attestato_settings');
    }
};
