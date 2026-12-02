<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Foto degli abbonamenti (piano add-on del 2/12/2026): a ogni abbonamento ricevuto dal portale si aggiunge una riga con
 * piano e versione, addon con la loro versione e quantità, soci, prezzo comunicato e limiti che ne sono derivati. Non si
 * cambia e non si cancella: è lo storico di ciò che il cliente ha comprato. I diritti in vigore restano in
 * core.org_entitlements (l'ultima riga). Nessun dato personale: solo codici, numeri e importi.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.org_subscriptions (
                org_id      uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                rev         bigint      NOT NULL CHECK (rev > 0),
                status      text        NOT NULL,
                snapshot    jsonb       NOT NULL,
                received_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, rev)
            )
        SQL);
        OrgSchema::grant('core.org_subscriptions', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.org_subscriptions');
    }
};
