<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lezione annullata e fondo del referente (passo E5, dal plugin fund_id/fund_base/fund_released): la quota accantonata
 * per quella lezione si riprende dal fondo (mai oltre il saldo) e si rimette se la lezione torna, si recupera o si scala
 * dal rinnovo. fund_base − fund_released è quanto non si è potuto riprendere (fondo già liquidato).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.lesson_credits
                ADD COLUMN fund_id uuid,
                ADD COLUMN fund_base integer NOT NULL DEFAULT 0 CHECK (fund_base >= 0),
                ADD COLUMN fund_released integer NOT NULL DEFAULT 0 CHECK (fund_released >= 0),
                ADD CONSTRAINT lesson_credits_fund_fk FOREIGN KEY (org_id, fund_id) REFERENCES app.funds(org_id, id)
        SQL);
        DB::statement('CREATE INDEX lesson_credits_fund ON app.lesson_credits (org_id, fund_id) WHERE fund_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.lesson_credits DROP COLUMN fund_id, DROP COLUMN fund_base, DROP COLUMN fund_released');
    }
};
