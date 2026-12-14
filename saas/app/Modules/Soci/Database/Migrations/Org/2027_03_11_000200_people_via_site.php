<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ospite registrato dal sito (dal plugin: «Registra un ospite senza socio ospitante (la prenotazione online non lo
 * richiede)»): chi chiede un posto dal sito senza essere socio diventa un ospite senza socio ospitante. true = nato così;
 * la scheda resta valida senza ospitante anche quando la segreteria la salva. Una colonna nuova e il vincolo «ospite = con
 * ospitante» allargato agli ospiti nati dal sito (solo loro possono stare senza ospitante).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.people ADD COLUMN via_site boolean NOT NULL DEFAULT false');
        DB::statement("ALTER TABLE app.people DROP CONSTRAINT people_host_only_guests, ADD CONSTRAINT people_host_only_guests CHECK ((type = 'guest') = (host_person_id IS NOT NULL) OR anonymized_at IS NOT NULL OR (type = 'guest' AND via_site AND host_person_id IS NULL))");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE app.people DROP CONSTRAINT people_host_only_guests, ADD CONSTRAINT people_host_only_guests CHECK ((type = 'guest') = (host_person_id IS NOT NULL) OR anonymized_at IS NOT NULL)");
        DB::statement('ALTER TABLE app.people DROP COLUMN via_site');
    }
};
