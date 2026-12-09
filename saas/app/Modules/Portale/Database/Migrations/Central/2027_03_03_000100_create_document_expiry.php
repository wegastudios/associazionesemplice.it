<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Documenti scaduti (decisioni del titolare del 9/12/2026): per ogni associazione l'ultimo giorno in cui aveva l'Archivio
 * documenti (per riconoscere la disdetta) e il lotto di file avvisato: giorno della cancellazione, primo avviso, avvisi
 * a 30 e a 7 giorni, ultima cancellazione. Solo date: nessun dato dei documenti.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.document_expiry (
                org_id          uuid        NOT NULL PRIMARY KEY REFERENCES core.orgs(id) ON DELETE CASCADE,
                archive_seen_on date,
                purge_on        date,
                noticed_at      timestamptz,
                notified_30     timestamptz,
                notified_7      timestamptz,
                purged_at       timestamptz,
                CHECK ((purge_on IS NULL) = (noticed_at IS NULL))
            )
        SQL);
        OrgSchema::grant('core.document_expiry', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.document_expiry');
    }
};
