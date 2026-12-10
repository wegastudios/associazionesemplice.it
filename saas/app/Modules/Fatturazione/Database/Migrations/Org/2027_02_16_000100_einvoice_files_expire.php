<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fine conservazione dei file XML (decisioni del titolare del 9/12/2026, saas/docs/ADDON.md): si toglie solo il contenuto
 * del file, la riga con i suoi dati e le ricevute resta. `file_expired_at` è la traccia. Le fatture emesse hanno già `xml`
 * che può essere vuoto; le ricevute no, perciò `xml` diventa facoltativo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE app.einvoices ADD COLUMN file_expired_at timestamptz');
        DB::statement('ALTER TABLE app.einvoice_inbox ADD COLUMN file_expired_at timestamptz, ALTER COLUMN xml DROP NOT NULL');
        DB::statement('ALTER TABLE app.einvoice_inbox ADD CONSTRAINT einvoice_inbox_xml_or_expired CHECK (xml IS NOT NULL OR file_expired_at IS NOT NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE app.einvoice_inbox DROP CONSTRAINT einvoice_inbox_xml_or_expired');
        DB::statement("UPDATE app.einvoice_inbox SET xml = '' WHERE xml IS NULL");
        DB::statement('ALTER TABLE app.einvoice_inbox DROP COLUMN file_expired_at, ALTER COLUMN xml SET NOT NULL');
        DB::statement('ALTER TABLE app.einvoices DROP COLUMN file_expired_at');
    }
};
