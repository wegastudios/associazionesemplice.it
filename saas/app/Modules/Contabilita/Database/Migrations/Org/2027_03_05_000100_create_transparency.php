<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Trasparenza dei contributi pubblici, L. 124/2017 (add-on Fiscale). Gli incassi si leggono dalla prima nota; qui solo:
 * `transparency_categories`: le voci d'entrata dei contributi pubblici, scelte dall'associazione;
 * `transparency_years`: per anno solare dei contributi, il giorno in cui l'associazione li ha pubblicati.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.transparency_categories (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                category_id uuid        NOT NULL,
                updated_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, category_id),
                FOREIGN KEY (org_id, category_id) REFERENCES app.categories(org_id, id)
            )
        SQL);
        OrgSchema::isolate('app.transparency_categories');
        OrgSchema::grant('app.transparency_categories', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.transparency_years (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                year         smallint    NOT NULL CHECK (year BETWEEN 2000 AND 2100),
                published_on date,
                updated_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, year)
            )
        SQL);
        OrgSchema::isolate('app.transparency_years');
        OrgSchema::grant('app.transparency_years', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.transparency_years');
        DB::statement('DROP TABLE app.transparency_categories');
    }
};
