<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nucleo familiare (dal plugin, confronto del 14/12/2026): il socio familiare indica il suo capofamiglia; con lo sconto
 * familiare dell'associazione la sua quota è ridotta. Solo una colonna nuova: permessi e isolamento della tabella restano.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.people ADD COLUMN family_head_id uuid, ADD CONSTRAINT people_family_head_fk FOREIGN KEY (org_id, family_head_id) REFERENCES app.people(org_id, id), ADD CONSTRAINT people_family_head_not_self CHECK (family_head_id IS NULL OR family_head_id <> id)');
        DB::statement('CREATE INDEX people_family_head ON app.people (org_id, family_head_id) WHERE family_head_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX app.people_family_head');
        DB::statement('ALTER TABLE app.people DROP CONSTRAINT people_family_head_not_self, DROP CONSTRAINT people_family_head_fk, DROP COLUMN family_head_id');
    }
};
