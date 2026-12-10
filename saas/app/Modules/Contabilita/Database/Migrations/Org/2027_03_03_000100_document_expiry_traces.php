<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Documenti a fine conservazione (9/12/2026): la traccia di un file cancellato per scadenza sugli allegati della prima nota
 * e sui giustificativi dei rimborsi. Solo colonne nuove: i permessi delle tabelle restano quelli di prima.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.transaction_attachments ADD COLUMN expired_at timestamptz');
        DB::statement('ALTER TABLE app.volunteer_refunds ADD COLUMN file_expired_at timestamptz');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.transaction_attachments DROP COLUMN expired_at');
        DB::statement('ALTER TABLE app.volunteer_refunds DROP COLUMN file_expired_at');
    }
};
