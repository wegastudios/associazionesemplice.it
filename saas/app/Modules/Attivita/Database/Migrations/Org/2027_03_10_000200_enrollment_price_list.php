<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Varianti del contributo dei corsi (dal plugin, confronto del 14/12/2026): la segreteria assegna a un iscritto uno dei
 * listini del corso («Secondo corso», «Famiglia»…). Solo una colonna nuova: permessi e isolamento della tabella restano.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.enrollments ADD COLUMN price_list text CHECK (length(price_list) <= 40)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.enrollments DROP COLUMN price_list');
    }
};
