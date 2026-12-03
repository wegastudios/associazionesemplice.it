<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Revisione chiavi del 3/12/2026 (K9): la vecchia tabella delle chiavi del Sito, sites.ai_keys, è rimasta dove non era
 * vuota (2027_02_15_000100_create_ai). Nessun codice la legge più (la chiave sta in app.ai_keys) e la funzione non è mai
 * stata accesa: si toglie, così una chiave vecchia non resta da nessuna parte. Chi l'aveva la reinserisce in «AI».
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP TABLE IF EXISTS sites.ai_keys');
    }

    public function down(): void
    {
        // Niente da ricreare: la chiave vive in app.ai_keys.
    }
};
