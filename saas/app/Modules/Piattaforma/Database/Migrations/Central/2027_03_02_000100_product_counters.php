<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Conteggi d'uso del gestionale (decisione del titolare del 7/12/2026): solo contatori giornalieri aggregati, senza persone,
 * operatori, enti, indirizzi o browser. Non sono dati personali: si conservano senza scadenza. Il ruolo dell'applicazione
 * aggiunge e incrementa, non cancella.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.product_counters (
                day    date    NOT NULL,
                event  text    NOT NULL CHECK (event IN ('login', 'onboarding_step', 'onboarding_completed', 'module_enabled')),
                detail text    NOT NULL DEFAULT '' CHECK (length(detail) <= 60),
                count  integer NOT NULL DEFAULT 0 CHECK (count >= 0),
                PRIMARY KEY (day, event, detail)
            )
        SQL);
        OrgSchema::grant('core.product_counters', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.product_counters');
    }
};
