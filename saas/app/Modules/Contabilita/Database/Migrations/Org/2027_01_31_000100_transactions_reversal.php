<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Storno dell'entrata (decisione del titolare 1/12/2026): la restituzione di un incasso è un'uscita sulla voce d'entrata
 * dell'incasso, segnata qui. Nel rendiconto si sottrae dall'entrata e non è un costo. Il diritto di inserire c'è già per
 * tutta la tabella: nessun permesso nuovo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.transactions ADD COLUMN reversal boolean NOT NULL DEFAULT false');
        DB::statement("ALTER TABLE app.transactions ADD CONSTRAINT transactions_reversal_is_expense CHECK (NOT reversal OR type = 'expense')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.transactions DROP COLUMN reversal');
    }
};
