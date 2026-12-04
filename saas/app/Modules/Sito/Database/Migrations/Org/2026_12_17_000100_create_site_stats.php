<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Statistiche senza cookie: solo quante volte al giorno è stata aperta ogni pagina. Niente indirizzo IP, niente user agent,
 * niente identificativi: la riga è (sito, giorno, pagina) e un contatore. Spente finché l'associazione non le accende.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE sites.sites ADD COLUMN stats_enabled boolean NOT NULL DEFAULT false');
        DB::statement(<<<'SQL'
            CREATE TABLE sites.site_visits (
                org_id   uuid    NOT NULL REFERENCES app.orgs(id),
                site_id  uuid    NOT NULL,
                day      date    NOT NULL,
                path     text    NOT NULL CHECK (length(path) <= 200),
                hits     integer NOT NULL DEFAULT 1 CHECK (hits >= 1),
                PRIMARY KEY (org_id, site_id, day, path),
                FOREIGN KEY (org_id, site_id) REFERENCES sites.sites(org_id, id) ON DELETE CASCADE
            )
        SQL);
        OrgSchema::isolate('sites.site_visits');
        OrgSchema::grant('sites.site_visits', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE sites.site_visits');
        DB::statement('ALTER TABLE sites.sites DROP COLUMN stats_enabled');
    }
};
