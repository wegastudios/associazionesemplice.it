<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moneta a fine anno sociale (dal plugin, CoinExpiry; decisione del titolare 1/12/2026): due tipi di voce nuovi nel libro della
 * moneta, sempre in aggiunta. «expire» toglie il saldo rimasto a fine anno sociale (una voce per persona e anno: la chiave è
 * l'etichetta «Scaduti a fine anno sociale <anno>»); «revive» lo rimette, tutto o in parte, una volta sola per scadenza
 * (ref_type «expire», ref_id = la voce scaduta), con il motivo obbligatorio. La tabella resta «solo aggiunte».
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.credit_entries ADD COLUMN reason text CHECK (length(reason) <= 190)');
        // I controlli sul tipo (quello della colonna e quello sul segno) si tolgono per nome trovato, poi si rimettono allargati.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE c record;
            BEGIN
                FOR c IN SELECT conname FROM pg_constraint
                         WHERE conrelid = 'app.credit_entries'::regclass AND contype = 'c' AND pg_get_constraintdef(oid) LIKE '%kind%'
                LOOP
                    EXECUTE format('ALTER TABLE app.credit_entries DROP CONSTRAINT %I', c.conname);
                END LOOP;
            END
            $$;
        SQL);
        DB::statement("ALTER TABLE app.credit_entries ADD CONSTRAINT credit_entries_kind_check CHECK (kind IN ('buy', 'spend', 'refund', 'adjust', 'expire', 'revive'))");
        DB::statement(<<<'SQL'
            ALTER TABLE app.credit_entries ADD CONSTRAINT credit_entries_sign_check CHECK (
                (kind IN ('buy', 'refund', 'revive') AND delta > 0) OR (kind IN ('spend', 'expire') AND delta < 0) OR kind = 'adjust'
            )
        SQL);
        DB::statement("ALTER TABLE app.credit_entries ADD CONSTRAINT credit_entries_revive_check CHECK (kind <> 'revive' OR (ref_type = 'expire' AND ref_id IS NOT NULL AND reason IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX credit_entries_expire_once ON app.credit_entries (org_id, person_id, label) WHERE kind = 'expire'");
        DB::statement("CREATE UNIQUE INDEX credit_entries_revive_once ON app.credit_entries (org_id, ref_id) WHERE kind = 'revive'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX app.credit_entries_revive_once');
        DB::statement('DROP INDEX app.credit_entries_expire_once');
        DB::statement('ALTER TABLE app.credit_entries DROP CONSTRAINT credit_entries_revive_check');
        DB::statement('ALTER TABLE app.credit_entries DROP CONSTRAINT credit_entries_sign_check');
        DB::statement('ALTER TABLE app.credit_entries DROP CONSTRAINT credit_entries_kind_check');
        DB::statement("ALTER TABLE app.credit_entries ADD CONSTRAINT credit_entries_kind_check CHECK (kind IN ('buy', 'spend', 'refund', 'adjust'))");
        DB::statement("ALTER TABLE app.credit_entries ADD CONSTRAINT credit_entries_check CHECK ((kind IN ('buy', 'refund') AND delta > 0) OR (kind = 'spend' AND delta < 0) OR kind = 'adjust')");
        DB::statement('ALTER TABLE app.credit_entries DROP COLUMN reason');
    }
};
