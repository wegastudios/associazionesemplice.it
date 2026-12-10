<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PDF e ZIP delle ricevute a fine conservazione (sì del titolare del 9/12/2026, testo del GRANT controllato da Audit):
 *  - un solo permesso nuovo su una tabella esistente: DELETE su app.receipt_files;
 *  - la traccia app.receipt_files_expired (tabella nuova, permessi standard): la ricevuta resta, il PDF non si rifà più.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.receipt_files_expired (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                receipt_id uuid        NOT NULL,
                expired_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, receipt_id),
                FOREIGN KEY (org_id, receipt_id) REFERENCES app.receipts(org_id, id)
            )
        SQL);
        OrgSchema::isolate('app.receipt_files_expired');
        OrgSchema::grant('app.receipt_files_expired', ['SELECT', 'INSERT']);
        DB::statement('GRANT DELETE ON app.receipt_files TO '.OrgSchema::appRole());
    }

    public function down(): void
    {
        DB::statement('REVOKE DELETE ON app.receipt_files FROM '.OrgSchema::appRole());
        DB::statement('DROP TABLE app.receipt_files_expired');
    }
};
