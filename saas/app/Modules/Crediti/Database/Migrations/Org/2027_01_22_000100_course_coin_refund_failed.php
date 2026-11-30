<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Restituzione in moneta non riuscita (iscrizione chiusa): resta in Bacheca finché la segreteria non la segna sistemata. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.course_coin_payments ADD COLUMN refund_failed_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.course_coin_payments DROP COLUMN refund_failed_at');
    }
};
