<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Collegamento con la prima nota: gli id dei movimenti che la fattura ha registrato (Ledger), tenuti qui e non come
 * chiave esterna perché la prima nota è di un altro modulo. Vuoti finché la fattura non è registrata.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.einvoices ADD COLUMN ledger_ids jsonb, ADD COLUMN ledger_at timestamptz');
        DB::statement('ALTER TABLE app.einvoices ADD CONSTRAINT einvoices_ledger_pair CHECK ((ledger_ids IS NULL) = (ledger_at IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.einvoices DROP CONSTRAINT einvoices_ledger_pair');
        DB::statement('ALTER TABLE app.einvoices DROP COLUMN ledger_ids, DROP COLUMN ledger_at');
    }
};
