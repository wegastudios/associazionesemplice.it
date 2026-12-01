<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Risorse con fondo (passo E7, dal plugin resources.fund_*): una parte di ogni incasso delle prenotazioni va in un fondo
 * scelto (per una risorsa data in gestione a terzi, o i cui incassi servono per altro). Importo fisso in centesimi o
 * percentuale in centesimi di punto, come per le attività.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE app.resources ADD COLUMN fund_mode text CHECK (fund_mode IN ('fixed', 'percent'))");
        DB::statement('ALTER TABLE app.resources ADD COLUMN fund_value integer CHECK (fund_value > 0)');
        DB::statement('ALTER TABLE app.resources ADD COLUMN fund_id uuid');
        DB::statement('ALTER TABLE app.resources ADD CONSTRAINT resources_fund FOREIGN KEY (org_id, fund_id) REFERENCES app.funds(org_id, id)');
        DB::statement('CREATE INDEX resources_fund_idx ON app.resources (org_id, fund_id) WHERE fund_id IS NOT NULL');
        DB::statement('ALTER TABLE app.resources ADD CONSTRAINT resources_fund_complete CHECK ((fund_mode IS NULL) = (fund_value IS NULL) AND (fund_mode IS NULL) = (fund_id IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.resources DROP CONSTRAINT resources_fund_complete');
        DB::statement('DROP INDEX app.resources_fund_idx');
        DB::statement('ALTER TABLE app.resources DROP CONSTRAINT resources_fund');
        DB::statement('ALTER TABLE app.resources DROP COLUMN fund_id');
        DB::statement('ALTER TABLE app.resources DROP COLUMN fund_value');
        DB::statement('ALTER TABLE app.resources DROP COLUMN fund_mode');
    }
};
