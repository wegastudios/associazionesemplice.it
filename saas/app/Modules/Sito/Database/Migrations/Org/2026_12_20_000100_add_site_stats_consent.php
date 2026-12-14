<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** L'ente può chiedere il consenso anche per le statistiche senza cookie (decisione di Luca, 10/12/2026). Spento di partenza. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE sites.sites ADD COLUMN stats_consent boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sites.sites DROP COLUMN stats_consent');
    }
};
