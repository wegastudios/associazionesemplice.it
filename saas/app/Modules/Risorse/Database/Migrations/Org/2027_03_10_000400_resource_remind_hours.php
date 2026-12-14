<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Promemoria delle prenotazioni di una risorsa (dal plugin, remind_hours; confronto del 14/12/2026): quante ore prima
 * (da 2 a 48) il socio riceve il promemoria. Vuoto = nessun promemoria. Solo una colonna nuova.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.resources ADD COLUMN remind_hours smallint CHECK (remind_hours BETWEEN 2 AND 48)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.resources DROP COLUMN remind_hours');
    }
};
