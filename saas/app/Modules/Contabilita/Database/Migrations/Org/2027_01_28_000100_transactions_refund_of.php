<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La restituzione di un incasso punta all'incasso che restituisce (passo R2, cancellazioni e rimborsi): così lo stesso
 * incasso non si restituisce due volte (singola iscrizione, poi eliminazione dell'attività).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.transactions ADD COLUMN refund_of uuid, ADD CONSTRAINT transactions_refund_of_fk FOREIGN KEY (org_id, refund_of) REFERENCES app.transactions(org_id, id)');
        DB::statement('CREATE INDEX transactions_refund_of ON app.transactions (org_id, refund_of) WHERE refund_of IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.transactions DROP COLUMN refund_of');
    }
};
