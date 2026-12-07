<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Stato della riscrittura del sito con l'AI, che gira in coda: ferma, in corso o fallita (con il messaggio per il cliente). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE sites.sites ADD COLUMN regen_status text NOT NULL DEFAULT 'idle' CHECK (regen_status IN ('idle', 'running', 'failed'))");
        DB::statement('ALTER TABLE sites.sites ADD COLUMN regen_message text CHECK (length(regen_message) <= 500)');
        DB::statement('ALTER TABLE sites.sites ADD COLUMN regen_started_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE sites.sites DROP COLUMN regen_started_at');
        DB::statement('ALTER TABLE sites.sites DROP COLUMN regen_message');
        DB::statement('ALTER TABLE sites.sites DROP COLUMN regen_status');
    }
};
