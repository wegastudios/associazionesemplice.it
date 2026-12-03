<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SumUp tra i metodi di pagamento online: chiave API (segreta, cifrata) e codice commerciante nelle impostazioni.
 * I controlli su «provider» ammettono già «sumup» (migrazione di Satispay). Nessun dato esistente cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.payment_settings
            ADD COLUMN sumup_enabled boolean NOT NULL DEFAULT false,
            ADD COLUMN sumup_merchant_code text CHECK (length(sumup_merchant_code) <= 40),
            ADD COLUMN sumup_api_key_enc bytea');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.payment_settings DROP COLUMN sumup_enabled, DROP COLUMN sumup_merchant_code, DROP COLUMN sumup_api_key_enc');
    }
};
