<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Risorse pagate nella moneta interna (dal plugin, resources.credit_cost e reservations.credits_paid):
 * - resources.credit_cost: quanto costa una fascia (o un periodo) in moneta; 0 = non si paga in moneta;
 * - reservations.credits_paid: quanto è stato pagato in moneta; tornando a 0 le unità tornano al socio (una volta sola).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.resources ADD COLUMN credit_cost integer NOT NULL DEFAULT 0 CHECK (credit_cost BETWEEN 0 AND 100000)');
        DB::statement('ALTER TABLE app.reservations ADD COLUMN credits_paid integer NOT NULL DEFAULT 0 CHECK (credits_paid BETWEEN 0 AND 100000)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.reservations DROP COLUMN credits_paid');
        DB::statement('ALTER TABLE app.resources DROP COLUMN credit_cost');
    }
};
