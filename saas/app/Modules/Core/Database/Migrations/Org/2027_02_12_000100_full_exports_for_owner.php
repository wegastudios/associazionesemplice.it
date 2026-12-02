<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Copie complete preparate dalla piattaforma per il titolare (Core\Contracts\OwnerExports): restano scaricabili per
 * qualche giorno invece che per qualche ora, e si ricorda chi dello staff le ha chieste.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.full_exports ADD COLUMN keep_days smallint CHECK (keep_days BETWEEN 1 AND 60), ADD COLUMN requested_by_staff uuid');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.full_exports DROP COLUMN keep_days, DROP COLUMN requested_by_staff');
    }
};
