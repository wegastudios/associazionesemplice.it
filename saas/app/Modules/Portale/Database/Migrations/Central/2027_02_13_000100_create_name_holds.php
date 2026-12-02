<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Riserve dei nomi di terzo livello mentre un cliente paga (contratto v3, «il nome è libero?»): il nome resta tenuto per
 * quell'ordine 30 minuti, così nessun altro lo prende tra la scelta e il pagamento. Scadute, non contano più e la pulizia
 * le toglie. Nessun dato personale: nome dell'indirizzo, riferimento dell'ordine del portale, scadenza.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.name_holds (
                name       text        PRIMARY KEY CHECK (name ~ '^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$'),
                order_ref  text        NOT NULL CHECK (length(order_ref) BETWEEN 1 AND 64),
                purpose    text        NOT NULL CHECK (purpose IN ('org', 'site')),
                held_until timestamptz NOT NULL
            )
        SQL);
        OrgSchema::grant('core.name_holds', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.name_holds');
    }
};
