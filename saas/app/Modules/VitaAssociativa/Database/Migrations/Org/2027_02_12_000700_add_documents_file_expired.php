<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Traccia «file cancellato per fine conservazione» sui documenti: la riga resta, il file no (decisione del 9/12/2026). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.documents ADD COLUMN file_expired_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.documents DROP COLUMN file_expired_at');
    }
};
