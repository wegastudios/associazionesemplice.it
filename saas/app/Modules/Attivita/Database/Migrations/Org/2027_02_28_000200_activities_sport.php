<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sport e disciplina dell'attività (come il plugin): finiscono nel file per le tessere degli enti. Li compila l'add-on Sport;
 * app.activities ha già UPDATE sull'intera tabella, nessun permesso nuovo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.activities ADD COLUMN sport text CHECK (length(sport) <= 60), ADD COLUMN discipline text CHECK (length(discipline) <= 120)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP COLUMN sport, DROP COLUMN discipline');
    }
};
