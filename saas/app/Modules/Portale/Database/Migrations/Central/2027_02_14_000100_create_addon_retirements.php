<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add-on tolti (decisione del titolare del 2/12/2026): quando un'associazione con abbonamento non ha più un pacchetto e
 * ha ancora dati di quell'add-on, si segna il giorno; i dati restano 12 mesi, invisibili e non esportabili, poi si
 * cancellano (con avvisi al titolare a 30 e a 7 giorni). Se il pacchetto torna prima, la riga si toglie e tutto riappare.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.addon_retirements (
                org_id      uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                package     text        NOT NULL CHECK (package ~ '^[a-z][a-z0-9_]{1,39}$'),
                stopped_on  date        NOT NULL,
                notified_30 timestamptz,
                notified_7  timestamptz,
                purged_at   timestamptz,
                PRIMARY KEY (org_id, package)
            )
        SQL);
        OrgSchema::grant('core.addon_retirements', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.addon_retirements');
    }
};
