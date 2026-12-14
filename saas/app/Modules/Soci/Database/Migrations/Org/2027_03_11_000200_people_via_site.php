<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ospite registrato dal sito (dal plugin: «Registra un ospite senza socio ospitante (la prenotazione online non lo
 * richiede)»): chi chiede un posto dal sito senza essere socio diventa un ospite senza socio ospitante. true = nato così;
 * la scheda resta valida senza ospitante anche quando la segreteria la salva. Solo una colonna nuova.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.people ADD COLUMN via_site boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.people DROP COLUMN via_site');
    }
};
