<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Attività sul sito dell'associazione (add-on Sito, decisioni del titolare del 2/12/2026): la scelta «sul sito», spenta di
 * partenza; una descrizione pubblica, diversa dalle note interne, che non vanno mai sul sito; la locandina, un file
 * cifrato come gli altri, che conta nello spazio unico dell'associazione. Il sito la legge da Attivita\Contracts\PublicActivities.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.activities
                ADD COLUMN on_site            boolean     NOT NULL DEFAULT false,
                ADD COLUMN public_description text        CHECK (length(public_description) <= 3000),
                ADD COLUMN poster_path        text        CHECK (length(poster_path) <= 200),
                ADD COLUMN poster_mime        text        CHECK (poster_mime IN ('image/jpeg', 'image/png', 'image/webp')),
                ADD COLUMN poster_size        bigint      CHECK (poster_size > 0),
                ADD COLUMN poster_sha256      char(64),
                ADD COLUMN site_updated_at    timestamptz,
                ADD CONSTRAINT activities_poster_complete CHECK (
                    (poster_path IS NULL) = (poster_mime IS NULL) AND (poster_path IS NULL) = (poster_size IS NULL)
                    AND (poster_path IS NULL) = (poster_sha256 IS NULL))
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP CONSTRAINT activities_poster_complete, DROP COLUMN on_site, DROP COLUMN public_description,
            DROP COLUMN poster_path, DROP COLUMN poster_mime, DROP COLUMN poster_size, DROP COLUMN poster_sha256, DROP COLUMN site_updated_at');
    }
};
