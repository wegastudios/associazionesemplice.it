<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ingresso con il QR delle prenotazioni di una risorsa (dal plugin, entry_qr; confronto del 14/12/2026): la scelta per
 * risorsa, spenta di partenza, e l'ingresso registrato sulla prenotazione (quando e da chi). Solo colonne nuove.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.resources ADD COLUMN entry_qr boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE app.reservations ADD COLUMN checked_in_at timestamptz, ADD COLUMN checked_in_by uuid');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.reservations DROP COLUMN checked_in_at, DROP COLUMN checked_in_by');
        DB::statement('ALTER TABLE app.resources DROP COLUMN entry_qr');
    }
};
