<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sconto con motivo (come il plugin, colonna discount_cents): l'importo incassato resta in amount_cents, lo sconto concesso
 * sulla stessa voce sta qui, e la voce conta come pagata per l'intero (importo + sconto). Il motivo va nella descrizione.
 * Colonna nuova con zero di partenza: i movimenti già registrati non cambiano.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.transactions ADD COLUMN discount_cents bigint NOT NULL DEFAULT 0 CHECK (discount_cents >= 0 AND discount_cents <= 100000000000)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.transactions DROP COLUMN discount_cents');
    }
};
