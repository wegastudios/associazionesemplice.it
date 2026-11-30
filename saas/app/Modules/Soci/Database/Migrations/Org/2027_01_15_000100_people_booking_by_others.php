<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Altri soci possono prenotarmi agli eventi e iscrivermi ai corsi» (dal plugin, people.no_booking_by_others; decisione del
 * titolare del 25/11/2026: acceso di partenza). true = il socio lo ha spento.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.people ADD COLUMN no_booking_by_others boolean NOT NULL DEFAULT false');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.people DROP COLUMN no_booking_by_others');
    }
};
