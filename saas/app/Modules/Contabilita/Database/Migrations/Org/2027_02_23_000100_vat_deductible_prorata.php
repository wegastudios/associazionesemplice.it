<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * IVA detraibile in parte (decisione del titolare, 3/12/2026). DA FAR CONTROLLARE AI CONSULENTI; fonti in VatRules.
 * - spesa in uso promiscuo: la percentuale detraibile della singola spesa (vuota = tutta detraibile);
 * - pro-rata dell'anno: la percentuale detraibile su tutti gli acquisti dell'anno (vuota = nessun pro-rata).
 * Percentuali in centesimi di punto (10000 = 100%).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE app.transactions ADD COLUMN vat_deductible_bp integer;
            ALTER TABLE app.transactions ADD CONSTRAINT transactions_vat_deductible_check
                CHECK (vat_deductible_bp IS NULL OR (vat_deductible_bp BETWEEN 0 AND 10000 AND type = 'expense' AND vat_rate IS NOT NULL));
            ALTER TABLE app.vat_years ADD COLUMN prorata_bp integer;
            ALTER TABLE app.vat_years ADD CONSTRAINT vat_years_prorata_check CHECK (prorata_bp IS NULL OR prorata_bp BETWEEN 0 AND 10000);
        SQL);
    }
};
