<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Biglietto QR delle prenotazioni (come il plugin: «Genera un QR per ogni prenotazione», spento di partenza, scelta per
 * singolo evento). Nessun permesso nuovo: app.activities ha già UPDATE sull'intera tabella.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.activities ADD COLUMN ticket_qr boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP COLUMN ticket_qr');
    }
};
