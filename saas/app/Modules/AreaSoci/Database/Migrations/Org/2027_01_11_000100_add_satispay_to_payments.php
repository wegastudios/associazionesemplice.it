<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Satispay tra i metodi di pagamento online: chiave di firma (privata, cifrata) e suo identificativo nelle impostazioni;
 * «satispay» e «sumup» (quest'ultimo arriva con la sua PR) ammessi come metodo nei pagamenti e negli eventi.
 * Nessun dato esistente cambia: le associazioni che non lo attivano non vedono differenze.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.payment_settings
            ADD COLUMN satispay_enabled boolean NOT NULL DEFAULT false,
            ADD COLUMN satispay_key_id text CHECK (length(satispay_key_id) <= 200),
            ADD COLUMN satispay_private_key_enc bytea,
            ADD COLUMN satispay_live boolean NOT NULL DEFAULT false');
        foreach (['online_payments', 'payment_webhook_events'] as $table) {
            DB::statement("ALTER TABLE app.{$table} DROP CONSTRAINT {$table}_provider_check");
            DB::statement("ALTER TABLE app.{$table} ADD CONSTRAINT {$table}_provider_check CHECK (provider IN ('stripe', 'paypal', 'satispay', 'sumup'))");
        }
    }

    public function down(): void
    {
        foreach (['online_payments', 'payment_webhook_events'] as $table) {
            DB::statement("ALTER TABLE app.{$table} DROP CONSTRAINT {$table}_provider_check");
            DB::statement("ALTER TABLE app.{$table} ADD CONSTRAINT {$table}_provider_check CHECK (provider IN ('stripe', 'paypal'))");
        }
        DB::statement('ALTER TABLE app.payment_settings DROP COLUMN satispay_enabled, DROP COLUMN satispay_key_id, DROP COLUMN satispay_private_key_enc, DROP COLUMN satispay_live');
    }
};
