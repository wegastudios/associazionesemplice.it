<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Chi paga davvero un incasso, quando non è la persona a cui si riferisce (dal plugin, transactions.payer_person_id): il mese
 * di corso di un altro socio iscritto da chi paga. L'incasso resta della persona (conta per i suoi mesi), la ricevuta è
 * intestata a chi paga.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.transactions ADD COLUMN payer_person_id uuid, ADD CONSTRAINT transactions_payer_fk FOREIGN KEY (org_id, payer_person_id) REFERENCES app.people(org_id, id)');
        DB::statement('CREATE INDEX transactions_payer ON app.transactions (org_id, payer_person_id) WHERE payer_person_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.transactions DROP COLUMN payer_person_id');
    }
};
