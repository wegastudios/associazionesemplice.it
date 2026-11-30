<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Cancella l'iscrizione» (passo R2, cancellazioni e rimborsi): la riga non si toglie, si segna cancellata. Il modello la
 * esclude da dovuti, elenchi, area soci e presenze; una nuova iscrizione della stessa persona la riattiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.enrollments ADD COLUMN cancelled_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.enrollments DROP COLUMN cancelled_at');
    }
};
