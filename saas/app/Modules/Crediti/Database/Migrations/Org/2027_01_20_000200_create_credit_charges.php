<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Addebiti dal vivo nella moneta interna con un QR (dal plugin, asem_credit_charges): lo staff indica quanto e per cosa,
 * il socio inquadra il QR e conferma entro 5 minuti. Il QR porta solo il codice casuale, nessun dato personale.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.credit_charges (
                org_id           uuid        NOT NULL REFERENCES app.orgs(id),
                id               uuid        NOT NULL,
                code             char(24)    NOT NULL CHECK (code ~ '^[a-f0-9]{24}$'),
                credits          integer     NOT NULL CHECK (credits BETWEEN 1 AND 100000),
                label            text        NOT NULL CHECK (length(label) BETWEEN 1 AND 190),
                activity_id      uuid,
                staff_user_id    uuid        NOT NULL,
                status           text        NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'paid', 'cancelled')),
                payer_person_id  uuid,
                entry_id         uuid,
                created_at       timestamptz NOT NULL DEFAULT now(),
                expires_at       timestamptz NOT NULL,
                paid_at          timestamptz,
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, code),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, payer_person_id) REFERENCES app.people(org_id, id),
                CHECK ((status = 'paid') = (paid_at IS NOT NULL AND payer_person_id IS NOT NULL))
            )
        SQL);
        DB::statement('CREATE INDEX credit_charges_activity ON app.credit_charges (org_id, activity_id) WHERE activity_id IS NOT NULL');
        DB::statement('CREATE INDEX credit_charges_payer ON app.credit_charges (org_id, payer_person_id) WHERE payer_person_id IS NOT NULL');
        OrgSchema::isolate('app.credit_charges');
        OrgSchema::grant('app.credit_charges', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.credit_charges');
    }
};
