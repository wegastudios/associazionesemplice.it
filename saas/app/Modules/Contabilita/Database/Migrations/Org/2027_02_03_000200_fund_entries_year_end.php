<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moneta dei fondi a fine anno sociale (dal plugin, CoinExpiry): la parte in moneta di un fondo scade con una voce «expire»
 * (solo moneta, una per fondo e anno: la chiave è la nota «Scaduti a fine anno sociale <anno>»); la segreteria la riattiva con
 * una voce «revive» legata alla scadenza (ref_entry_id), con il motivo, una volta sola in tutti i fondi. Gli euro non si
 * toccano. La tabella resta «solo aggiunte».
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.fund_entries ADD COLUMN ref_entry_id uuid');
        DB::statement('ALTER TABLE app.fund_entries ADD COLUMN reason text CHECK (length(reason) <= 190)');
        DB::statement('ALTER TABLE app.fund_entries ADD CONSTRAINT fund_entries_ref_entry_fk FOREIGN KEY (org_id, ref_entry_id) REFERENCES app.fund_entries(org_id, id)');
        // Indice della chiave esterna e, insieme, la regola «una volta sola» (in qualunque fondo).
        DB::statement('CREATE UNIQUE INDEX fund_entries_revive_once ON app.fund_entries (org_id, ref_entry_id) WHERE ref_entry_id IS NOT NULL');
        DB::statement("CREATE UNIQUE INDEX fund_entries_expire_once ON app.fund_entries (org_id, fund_id, note) WHERE kind = 'expire'");
        DB::statement('ALTER TABLE app.fund_entries DROP CONSTRAINT fund_entries_kind_check');
        DB::statement("ALTER TABLE app.fund_entries ADD CONSTRAINT fund_entries_kind_check CHECK (kind IN ('share', 'release', 'payout', 'expire', 'revive'))");
        DB::statement("ALTER TABLE app.fund_entries ADD CONSTRAINT fund_entries_coins_only_check CHECK (kind NOT IN ('expire', 'revive') OR cents = 0)");
        DB::statement("ALTER TABLE app.fund_entries ADD CONSTRAINT fund_entries_revive_check CHECK (kind <> 'revive' OR (ref_entry_id IS NOT NULL AND reason IS NOT NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.fund_entries DROP CONSTRAINT fund_entries_revive_check');
        DB::statement('ALTER TABLE app.fund_entries DROP CONSTRAINT fund_entries_coins_only_check');
        DB::statement('ALTER TABLE app.fund_entries DROP CONSTRAINT fund_entries_kind_check');
        DB::statement("ALTER TABLE app.fund_entries ADD CONSTRAINT fund_entries_kind_check CHECK (kind IN ('share', 'release', 'payout'))");
        DB::statement('DROP INDEX app.fund_entries_expire_once');
        DB::statement('DROP INDEX app.fund_entries_revive_once');
        DB::statement('ALTER TABLE app.fund_entries DROP CONSTRAINT fund_entries_ref_entry_fk');
        DB::statement('ALTER TABLE app.fund_entries DROP COLUMN reason');
        DB::statement('ALTER TABLE app.fund_entries DROP COLUMN ref_entry_id');
    }
};
