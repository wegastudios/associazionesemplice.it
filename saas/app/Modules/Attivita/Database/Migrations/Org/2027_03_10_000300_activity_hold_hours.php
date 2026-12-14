<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Posto liberato se non si paga (dal plugin, Holds; confronto del 14/12/2026): le ore entro cui chi prenota un evento con
 * i posti limitati e un contributo deve versare. Vuoto = il posto non si libera mai. Solo una colonna nuova.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.activities ADD COLUMN hold_hours smallint CHECK (hold_hours BETWEEN 1 AND 720)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP COLUMN hold_hours');
    }
};
