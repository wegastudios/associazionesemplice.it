<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registro dei cespiti: il piano di ammortamento scelto per il bene (decisione del titolare, 3/12/2026). `straight`:
 * quote costanti sul costo (come finora, di partenza per tutti i beni già registrati); `declining`: quote decrescenti,
 * l'aliquota sul valore residuo dell'inizio dell'anno (DA FAR CONTROLLARE AI CONSULENTI).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE app.gl_assets ADD COLUMN method text NOT NULL DEFAULT 'straight' CHECK (method IN ('straight', 'declining'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.gl_assets DROP COLUMN method');
    }
};
