<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Relazione di missione (Mod. C, titolare 9/12/2026): il testo di ogni punto del modello, per anno fiscale. Con l'anno
 * chiuso non si cambia (annualità chiusa fotografata).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.mission_reports (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                year       smallint    NOT NULL CHECK (year BETWEEN 2000 AND 2100),
                section    text        NOT NULL CHECK (section ~ '^[a-z0-9_]{1,40}$'),
                body       text        NOT NULL CHECK (length(body) <= 20000),
                updated_by uuid,
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, year, section)
            )
        SQL);
        OrgSchema::isolate('app.mission_reports');
        OrgSchema::grant('app.mission_reports', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.mission_reports');
    }
};
