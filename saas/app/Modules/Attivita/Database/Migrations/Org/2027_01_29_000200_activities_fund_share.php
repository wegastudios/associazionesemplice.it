<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La parte di ogni incasso dell'attività che va nel fondo del referente (dal plugin, fund_mode/fund_value, passo E1):
 * importo fisso in centesimi, oppure percentuale in centesimi di punto (2550 = 25,50%, al massimo 100%).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.activities
                ADD COLUMN fund_mode  text CHECK (fund_mode IN ('fixed', 'percent')),
                ADD COLUMN fund_value integer CHECK (fund_value BETWEEN 1 AND 100000000),
                ADD CONSTRAINT activities_fund_pair CHECK ((fund_mode IS NULL) = (fund_value IS NULL)),
                ADD CONSTRAINT activities_fund_percent CHECK (fund_mode IS DISTINCT FROM 'percent' OR fund_value <= 10000)
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP COLUMN fund_mode, DROP COLUMN fund_value');
    }
};
