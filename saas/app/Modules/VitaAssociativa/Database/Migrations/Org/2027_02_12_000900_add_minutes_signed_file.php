<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Verbale firmato (come nel plugin, decisione del 14/12/2026): il file ricaricato (PDF, JPG, PNG) con la sua impronta
 * e, se il PDF ha una firma digitale, nome e data come scritti nel file. signed_expired_at è la traccia del file
 * cancellato per fine conservazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.minutes
                ADD COLUMN signed_kind       text        CHECK (signed_kind IN ('digital', 'hand')),
                ADD COLUMN signed_path       text        CHECK (length(signed_path) <= 200),
                ADD COLUMN signed_name       text        CHECK (length(signed_name) <= 190),
                ADD COLUMN signed_mime       text        CHECK (length(signed_mime) <= 120),
                ADD COLUMN signed_size       bigint      CHECK (signed_size > 0),
                ADD COLUMN signed_sha256     text        CHECK (length(signed_sha256) <= 64),
                ADD COLUMN signed_info       text        CHECK (length(signed_info) <= 255),
                ADD COLUMN signed_at         timestamptz,
                ADD COLUMN signed_by         uuid,
                ADD COLUMN signed_expired_at timestamptz,
                ADD CONSTRAINT minutes_signed_whole CHECK (
                    (signed_path IS NULL) = (signed_kind IS NULL) AND (signed_path IS NULL) = (signed_sha256 IS NULL)
                    AND (signed_path IS NULL OR (signed_name IS NOT NULL AND signed_mime IS NOT NULL AND signed_size IS NOT NULL AND signed_at IS NOT NULL))
                )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.minutes DROP CONSTRAINT minutes_signed_whole, DROP COLUMN signed_kind, DROP COLUMN signed_path, DROP COLUMN signed_name, DROP COLUMN signed_mime, DROP COLUMN signed_size, DROP COLUMN signed_sha256, DROP COLUMN signed_info, DROP COLUMN signed_at, DROP COLUMN signed_by, DROP COLUMN signed_expired_at');
    }
};
