<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Foto dei beni dell'inventario e logo delle convenzioni (dal plugin): un'immagine per riga, cifrata fuori dal database
 * (Cifratura\Contracts\EncryptedFiles). Le colonne sono tutte piene o tutte vuote.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['inventory_items', 'conventions'] as $table) {
            DB::statement("ALTER TABLE app.{$table}
                ADD COLUMN image_path   text CHECK (length(image_path) <= 200),
                ADD COLUMN image_name   text CHECK (length(image_name) <= 190),
                ADD COLUMN image_mime   text CHECK (length(image_mime) <= 100),
                ADD COLUMN image_size   bigint CHECK (image_size > 0),
                ADD COLUMN image_sha256 char(64),
                ADD CONSTRAINT {$table}_image_all_or_none CHECK ((image_path IS NULL) = (image_name IS NULL) AND (image_path IS NULL) = (image_mime IS NULL) AND (image_path IS NULL) = (image_size IS NULL) AND (image_path IS NULL) = (image_sha256 IS NULL))");
        }
    }

    public function down(): void
    {
        foreach (['inventory_items', 'conventions'] as $table) {
            DB::statement("ALTER TABLE app.{$table} DROP CONSTRAINT {$table}_image_all_or_none, DROP COLUMN image_path, DROP COLUMN image_name, DROP COLUMN image_mime, DROP COLUMN image_size, DROP COLUMN image_sha256");
        }
    }
};
