<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Voce gratis (come il plugin; decisione di Audit del 14/12/2026): un incasso a 0 € è ammesso SOLO se è un'entrata con uno
 * sconto maggiore di zero (la voce conta come pagata per lo sconto). Per tutto il resto, giroconti, spese e rimborsi compresi,
 * l'importo resta maggiore di zero. Una ricevuta di sole voci gratis vale 0 €, come nel plugin.
 * Si cambiano solo i due vincoli: nessun dato registrato cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.transactions DROP CONSTRAINT '.self::constraint('app.transactions', '%amount_cents > 0%'));
        DB::statement("ALTER TABLE app.transactions ADD CONSTRAINT transactions_amount_cents_check CHECK (amount_cents <= 100000000000 AND (amount_cents > 0 OR (amount_cents = 0 AND discount_cents > 0 AND type = 'income')))");
        DB::statement('ALTER TABLE app.receipts DROP CONSTRAINT '.self::constraint('app.receipts', '%total_cents > 0%'));
        DB::statement('ALTER TABLE app.receipts ADD CONSTRAINT receipts_total_cents_check CHECK (total_cents >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.transactions DROP CONSTRAINT transactions_amount_cents_check');
        DB::statement('ALTER TABLE app.transactions ADD CONSTRAINT transactions_amount_cents_check CHECK (amount_cents > 0 AND amount_cents <= 100000000000)');
        DB::statement('ALTER TABLE app.receipts DROP CONSTRAINT receipts_total_cents_check');
        DB::statement('ALTER TABLE app.receipts ADD CONSTRAINT receipts_total_cents_check CHECK (total_cents > 0)');
    }

    /** Il nome del vincolo CHECK della tabella che contiene la condizione (Postgres l'ha chiamato da sé alla creazione). */
    private static function constraint(string $table, string $like): string
    {
        $name = DB::scalar('SELECT conname FROM pg_constraint WHERE conrelid = ?::regclass AND contype = \'c\' AND pg_get_constraintdef(oid) LIKE ?', [$table, $like]);

        return is_string($name) ? '"'.str_replace('"', '""', $name).'"' : throw new RuntimeException("Vincolo non trovato su {$table}.");
    }
};
