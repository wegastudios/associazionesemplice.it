<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spese attribuite ai fondi e discrepanze approvate (dal plugin, ExpenseFunds e Discrepancies, passi E9b-E9c).
 *
 * `expense_funds`: una riga collega una spesa a un fondo per un importo. La riga senza fondo (fund_id vuoto, importo zero)
 * vuol dire «nessun fondo, non attribuire». Le righe non si cancellano: annullare scrive undone_at e undone_by, e la riga
 * annullata dice che la spesa è già stata trattata (non si riattribuisce da sola).
 *
 * `discrepancy_approvals`: una discrepanza di fine anno approvata a mano per portarla al nuovo anno, valida solo per quel
 * tipo, quella voce e quell'importo. Togliere l'approvazione scrive revoked_at: resta la traccia.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.expense_funds (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                id         uuid        NOT NULL,
                tx_id      uuid        NOT NULL,
                fund_id    uuid,
                cents      bigint      NOT NULL CHECK (cents BETWEEN 0 AND 100000000000),
                source     text        NOT NULL CHECK (source IN ('auto', 'manual')),
                created_by uuid,
                created_at timestamptz NOT NULL DEFAULT now(),
                undone_at  timestamptz,
                undone_by  uuid,
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, tx_id)   REFERENCES app.transactions(org_id, id),
                FOREIGN KEY (org_id, fund_id) REFERENCES app.funds(org_id, id),
                CHECK ((fund_id IS NULL AND cents = 0) OR (fund_id IS NOT NULL AND cents > 0))
            )
        SQL);
        DB::statement('CREATE INDEX expense_funds_tx ON app.expense_funds (org_id, tx_id)');
        DB::statement('CREATE INDEX expense_funds_fund ON app.expense_funds (org_id, fund_id) WHERE fund_id IS NOT NULL');
        OrgSchema::isolate('app.expense_funds');
        OrgSchema::grant('app.expense_funds', ['SELECT', 'INSERT']);
        DB::statement('GRANT UPDATE (undone_at, undone_by) ON app.expense_funds TO '.OrgSchema::appRole());

        DB::statement(<<<'SQL'
            CREATE TABLE app.discrepancy_approvals (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                kind        text        NOT NULL CHECK (kind IN ('fund', 'expense', 'credit', 'recon_uncovered', 'recon_unpaid', 'unattached')),
                ref         text        NOT NULL CHECK (length(ref) BETWEEN 1 AND 64),
                cents       bigint      NOT NULL CHECK (cents BETWEEN 0 AND 100000000000),
                fiscal_year smallint    NOT NULL,
                note        text        NOT NULL DEFAULT '' CHECK (length(note) <= 255),
                approved_by uuid,
                approved_at timestamptz NOT NULL DEFAULT now(),
                revoked_at  timestamptz,
                revoked_by  uuid,
                PRIMARY KEY (org_id, id)
            )
        SQL);
        // Una sola approvazione valida per voce.
        DB::statement('CREATE UNIQUE INDEX discrepancy_approvals_live ON app.discrepancy_approvals (org_id, kind, ref) WHERE revoked_at IS NULL');
        OrgSchema::isolate('app.discrepancy_approvals');
        OrgSchema::grant('app.discrepancy_approvals', ['SELECT', 'INSERT']);
        DB::statement('GRANT UPDATE (revoked_at, revoked_by) ON app.discrepancy_approvals TO '.OrgSchema::appRole());
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.discrepancy_approvals');
        DB::statement('DROP TABLE app.expense_funds');
    }
};
