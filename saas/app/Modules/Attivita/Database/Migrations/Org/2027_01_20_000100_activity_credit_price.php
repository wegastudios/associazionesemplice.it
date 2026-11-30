<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prezzo di un'attività nella moneta interna (dal plugin, activities.credit_price): vuoto = non si paga in moneta. Con un
 * valore l'attività compare nell'addebito dal vivo dello staff e l'importo si compila da solo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.activities ADD COLUMN credit_price integer CHECK (credit_price BETWEEN 1 AND 100000)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.activities DROP COLUMN credit_price');
    }
};
