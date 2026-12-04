<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Orario settimanale dei corsi (piano turni del 4/12/2026, PR 1): le fasce di ogni giorno della settimana con inizio e
 * fine, valide da una data e fino a una data (Attivita\Rules\CourseSchedule). Vuoto = corso senza orario, come finora.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.activities
                ADD COLUMN schedule jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(schedule) = 'array' AND jsonb_array_length(schedule) <= 28)
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP COLUMN schedule');
    }
};
