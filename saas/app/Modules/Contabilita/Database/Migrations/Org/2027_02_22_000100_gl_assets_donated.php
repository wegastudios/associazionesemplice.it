<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registro dei cespiti: il bene ricevuto in dono (decisione del titolare, 3/12/2026). Senza spesa nella prima nota: entra
 * al valore normale (`cost_cents`) con un provento tra le erogazioni liberali (A.R4 del Mod. B). DA FAR CONTROLLARE AI
 * CONSULENTI.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.gl_assets ADD COLUMN donated boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE app.gl_assets ADD CONSTRAINT gl_assets_donated_no_tx CHECK (NOT donated OR (tx_id IS NULL AND prior_cents = 0))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.gl_assets DROP CONSTRAINT gl_assets_donated_no_tx');
        DB::statement('ALTER TABLE app.gl_assets DROP COLUMN donated');
    }
};
