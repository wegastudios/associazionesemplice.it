<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le ricariche di fatture non scadono più il 31 dicembre: ogni ricarica ha la sua scadenza, 12 mesi dopo l'acquisto
 * (correzione dei consulenti, 2/12/2026). Il consumo è: prima le fatture comprese nell'anno solare, poi le ricariche,
 * dalla più vecchia. La colonna nuova è vuota per le righe esistenti; il vincolo si aggiunge senza fermare le scritture
 * e si valida subito dopo (la funzione è spenta, la tabella è vuota).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.einvoice_entries ADD COLUMN expires_at timestamptz');
        DB::statement("ALTER TABLE app.einvoice_entries ADD CONSTRAINT einvoice_entries_expiry CHECK ((kind = 'topup') = (expires_at IS NOT NULL)) NOT VALID");
        DB::statement('ALTER TABLE app.einvoice_entries VALIDATE CONSTRAINT einvoice_entries_expiry');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.einvoice_entries DROP CONSTRAINT einvoice_entries_expiry');
        DB::statement('ALTER TABLE app.einvoice_entries DROP COLUMN expires_at');
    }
};
