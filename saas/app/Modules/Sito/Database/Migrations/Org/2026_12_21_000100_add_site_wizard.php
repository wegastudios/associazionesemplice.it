<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Percorso guidato del sito (marchio, schema di prova, blocchi, materiali): lo stato sta sul sito, in un documento solo. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE sites.sites ADD COLUMN wizard jsonb');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sites.sites DROP COLUMN wizard');
    }
};
