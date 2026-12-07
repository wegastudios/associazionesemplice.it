<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Eventi «annullabili» (come il plugin, CancelPolicy; decisione del titolare del 7/12/2026: «il socio può annullare da solo se è
 * previsto, altrimenti chiede alla segreteria»). Una prenotazione gratuita si annulla sempre fino all'inizio; una a pagamento solo
 * se l'evento è annullabile, entro il termine scelto (24h, 48h, una settimana prima; vuoto = 48 ore come il plugin).
 * Nessun permesso nuovo: app.activities ha già UPDATE sull'intera tabella.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.activities
                ADD COLUMN cancellable boolean NOT NULL DEFAULT false,
                ADD COLUMN cancel_policy text CHECK (cancel_policy IN ('24h', '48h', '7d'))
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP COLUMN cancel_policy, DROP COLUMN cancellable');
    }
};
