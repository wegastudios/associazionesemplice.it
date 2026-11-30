<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Nessuna lezione nei giorni festivi e di chiusura» per corso (dal plugin, activities.red_days e red_periods): red_periods
 * sono i periodi in cui la scelta è stata accesa («dal:al,dal:», al escluso), così le date passate non cambiano. I corsi
 * esistenti restano «c'è lezione»; per i corsi nuovi il modulo propone la scelta accesa.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE app.activities ADD COLUMN red_days boolean NOT NULL DEFAULT false,
            ADD COLUMN red_periods text NOT NULL DEFAULT '' CHECK (length(red_periods) <= 1000)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP COLUMN red_days, DROP COLUMN red_periods');
    }
};
