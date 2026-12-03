<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Add-on Sport (dal plugin: insurance): le polizze assicurative dei volontari (compagnia, numero, periodo di copertura). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.sport_insurance (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                id         uuid        NOT NULL,
                person_id  uuid        NOT NULL,
                company    text        NOT NULL CHECK (length(btrim(company)) BETWEEN 1 AND 120),
                policy_no  text        NOT NULL DEFAULT '' CHECK (length(policy_no) <= 80),
                valid_from date        NOT NULL,
                valid_to   date        NOT NULL,
                notes      text        NOT NULL DEFAULT '' CHECK (length(notes) <= 255),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK (valid_to >= valid_from)
            )
        SQL);
        DB::statement('CREATE INDEX sport_insurance_person ON app.sport_insurance (org_id, person_id, valid_to DESC)');
        OrgSchema::isolate('app.sport_insurance');
        // DELETE: una polizza registrata per errore si toglie, e quando una persona è eliminata le sue polizze si cancellano.
        OrgSchema::grant('app.sport_insurance', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.sport_insurance');
    }
};
