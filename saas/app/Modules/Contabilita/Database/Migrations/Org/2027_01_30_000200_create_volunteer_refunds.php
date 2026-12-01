<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rimborsi spese dei volontari (dal plugin, Refunds, passo E8a). Una riga per richiesta: tipo (spesa documentata,
 * autocertificazione, chilometrico), data e importo della spesa, stato e decisioni. «number» è il «N.» mostrato, unico
 * nell'associazione. Il giustificativo è cifrato fuori dal database come i certificati medici (nome del file cifrato).
 * Al pagamento la riga si collega all'uscita in prima nota (tx_id); se quell'uscita viene stornata il rimborso torna da pagare.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.volunteer_refunds (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL,
                number        integer     NOT NULL CHECK (number > 0),
                person_id     uuid        NOT NULL,
                kind          text        NOT NULL CHECK (kind IN ('documented', 'selfcert', 'km')),
                expense_date  date        NOT NULL,
                description   text        NOT NULL CHECK (length(description) BETWEEN 1 AND 255),
                activity_id   uuid,
                km            integer     CHECK (km > 0),
                amount_cents  bigint      NOT NULL CHECK (amount_cents BETWEEN 1 AND 100000000),
                status        text        NOT NULL DEFAULT 'requested' CHECK (status IN ('requested', 'approved', 'rejected', 'paid', 'cancelled')),
                file_path     text        CHECK (length(file_path) <= 200),
                file_name_enc bytea,
                file_mime     text        CHECK (length(file_mime) <= 100),
                file_size     bigint      CHECK (file_size >= 0),
                file_sha256   char(64),
                decided_by    uuid,
                decided_on    date,
                reject_reason text        CHECK (length(reject_reason) <= 255),
                paid_on       date,
                paid_by       uuid,
                account_id    uuid,
                tx_id         uuid,
                requested_by  uuid,
                created_at    timestamptz NOT NULL DEFAULT now(),
                updated_at    timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, number),
                FOREIGN KEY (org_id, person_id)   REFERENCES app.people(org_id, id),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, account_id)  REFERENCES app.accounts(org_id, id),
                FOREIGN KEY (org_id, tx_id)       REFERENCES app.transactions(org_id, id),
                CHECK ((file_path IS NULL) = (file_sha256 IS NULL)),
                CHECK ((kind = 'km') = (km IS NOT NULL)),
                CHECK (status <> 'paid' OR (tx_id IS NOT NULL AND paid_on IS NOT NULL)),
                CHECK (status <> 'rejected' OR reject_reason IS NOT NULL)
            )
        SQL);
        DB::statement('CREATE INDEX volunteer_refunds_person ON app.volunteer_refunds (org_id, person_id, expense_date)');
        DB::statement('CREATE INDEX volunteer_refunds_activity ON app.volunteer_refunds (org_id, activity_id) WHERE activity_id IS NOT NULL');
        DB::statement('CREATE INDEX volunteer_refunds_account ON app.volunteer_refunds (org_id, account_id) WHERE account_id IS NOT NULL');
        DB::statement('CREATE INDEX volunteer_refunds_tx ON app.volunteer_refunds (org_id, tx_id) WHERE tx_id IS NOT NULL');
        DB::statement('CREATE INDEX volunteer_refunds_status ON app.volunteer_refunds (org_id, status, created_at)');
        OrgSchema::isolate('app.volunteer_refunds');
        OrgSchema::grant('app.volunteer_refunds', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.volunteer_refunds');
    }
};
