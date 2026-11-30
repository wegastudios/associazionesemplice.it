<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mese di corso pagato in moneta e fondo del referente (passo E6, dal plugin fund_entry/fund_coins): la quota del
 * volontario si accantona in moneta; qui la voce del fondo e quante unità, per riprenderle a una lezione annullata o a
 * un'iscrizione cancellata.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.course_coin_payments
                ADD COLUMN fund_entry_id uuid,
                ADD COLUMN fund_coins integer NOT NULL DEFAULT 0 CHECK (fund_coins >= 0),
                ADD CONSTRAINT course_coin_payments_fund_entry_fk FOREIGN KEY (org_id, fund_entry_id) REFERENCES app.fund_entries(org_id, id)
        SQL);
        DB::statement('CREATE INDEX course_coin_payments_fund_entry ON app.course_coin_payments (org_id, fund_entry_id) WHERE fund_entry_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.course_coin_payments DROP COLUMN fund_entry_id, DROP COLUMN fund_coins');
    }
};
