<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Certificati medici cancellati come traccia vuota (decisione D1 di Audit, 1/12/2026): senza un permesso DELETE la riga
 * resta, ma solo con id, persona, data della cancellazione e il perché (purge_reason). File, tipo, medico e date si
 * azzerano: per questo tipo e date diventano facoltativi, ma solo nelle righe cancellate.
 *
 * keep_until: «Tienilo ancora 12 mesi» dalla pagina dei certificati (conservazione, come CertificateRetention del plugin).
 *
 * Le righe già tolte con «Togli» prima di oggi avevano ancora tipo, medico e date cifrati: diventano tracce vuote anche
 * loro, con il motivo «manual». Nessun permesso del ruolo dell'applicazione cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE app.medical_certs
                ALTER COLUMN kind_enc DROP NOT NULL,
                ALTER COLUMN issued_on DROP NOT NULL,
                ALTER COLUMN expires_on DROP NOT NULL,
                ADD COLUMN purge_reason text CHECK (purge_reason IN ('person_deleted', 'replaced', 'expired', 'manual')),
                ADD COLUMN keep_until date,
                ADD CONSTRAINT medical_certs_live_complete CHECK (deleted_at IS NOT NULL OR (kind_enc IS NOT NULL AND issued_on IS NOT NULL AND expires_on IS NOT NULL)),
                ADD CONSTRAINT medical_certs_reason_only_deleted CHECK (purge_reason IS NULL OR deleted_at IS NOT NULL)
        SQL);

        // Le righe tolte prima di oggi, di tutte le associazioni: la RLS forzata si toglie solo per questa transazione.
        DB::statement('ALTER TABLE app.medical_certs NO FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            UPDATE app.medical_certs
               SET kind_enc = NULL, doctor_enc = NULL, file_name_enc = NULL, file_path = NULL, file_mime = NULL, file_size = NULL,
                   file_sha256 = NULL, issued_on = NULL, expires_on = NULL, purge_reason = 'manual', updated_at = now()
             WHERE deleted_at IS NOT NULL
        SQL);
        DB::statement('ALTER TABLE app.medical_certs FORCE ROW LEVEL SECURITY');
    }

    public function down(): void
    {
        // Le tracce vuote non tornano complete: tipo e date restano facoltativi.
        DB::statement('ALTER TABLE app.medical_certs DROP CONSTRAINT medical_certs_reason_only_deleted, DROP CONSTRAINT medical_certs_live_complete, DROP COLUMN keep_until, DROP COLUMN purge_reason');
    }
};
