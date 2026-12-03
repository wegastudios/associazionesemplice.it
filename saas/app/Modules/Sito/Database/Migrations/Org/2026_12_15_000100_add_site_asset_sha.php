<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Impronta del file cifrato: serve a rileggerlo e a controllare che non sia stato alterato. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE sites.site_assets ADD COLUMN sha256 text NOT NULL DEFAULT ''");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sites.site_assets DROP COLUMN sha256');
    }
};
