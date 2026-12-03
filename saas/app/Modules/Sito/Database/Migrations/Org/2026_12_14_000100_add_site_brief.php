<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Le risposte del questionario si conservano nel sito: servono a ogni rigenerazione (solo testi scritti dal cliente). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE sites.sites ADD COLUMN brief jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(brief) = 'object')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sites.sites DROP COLUMN brief');
    }
};
