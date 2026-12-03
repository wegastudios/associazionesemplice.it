<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registro, per lo staff, delle copie complete preparate per i titolari (Core\Contracts\OwnerExports): nel database
 * condiviso, perché la pagina della piattaforma le elenca tutte senza entrare nel database di ogni associazione.
 * - owner_export_batches: le richieste «per tutte le associazioni», che un lavoro in coda svolge;
 * - owner_exports: una riga per associazione e copia, con lo stato copiato da app.full_exports quando cambia; una
 *   associazione che non si è potuta preparare (senza titolare, copia già in corso) ha la riga con il motivo.
 * Nessun dato dei soci: solo id, stato, date e numeri.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.owner_export_batches (
                id                 uuid        PRIMARY KEY,
                days               smallint    NOT NULL CHECK (days BETWEEN 1 AND 60),
                requested_by_staff uuid        REFERENCES core.platform_staff(id) ON DELETE SET NULL,
                status             text        NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'done', 'failed')),
                orgs               integer     NOT NULL DEFAULT 0,
                queued             integer     NOT NULL DEFAULT 0,
                not_prepared       integer     NOT NULL DEFAULT 0,
                created_at         timestamptz NOT NULL DEFAULT now(),
                finished_at        timestamptz
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE core.owner_exports (
                id                 uuid        PRIMARY KEY,
                org_id             uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                export_id          uuid,
                batch_id           uuid        REFERENCES core.owner_export_batches(id) ON DELETE SET NULL,
                days               smallint    NOT NULL CHECK (days BETWEEN 1 AND 60),
                requested_by_staff uuid        REFERENCES core.platform_staff(id) ON DELETE SET NULL,
                status             text        NOT NULL CHECK (status IN ('queued', 'running', 'ready', 'failed', 'not_prepared')),
                reason             text,
                created_at         timestamptz NOT NULL DEFAULT now(),
                started_at         timestamptz,
                finished_at        timestamptz,
                expires_at         timestamptz
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX owner_exports_export ON core.owner_exports (export_id) WHERE export_id IS NOT NULL');
        DB::statement('CREATE INDEX owner_exports_created ON core.owner_exports (created_at DESC)');
        DB::statement('CREATE INDEX owner_exports_org ON core.owner_exports (org_id)');
        DB::statement('CREATE INDEX owner_exports_batch ON core.owner_exports (batch_id) WHERE batch_id IS NOT NULL');
        // L'applicazione scrive le righe dentro il contesto dell'associazione (richiesta e lavoro della copia) e le legge
        // dalla pagina dello staff; non le cancella mai (le toglie solo la cancellazione dell'associazione).
        OrgSchema::grant('core.owner_export_batches', ['SELECT', 'INSERT', 'UPDATE']);
        OrgSchema::grant('core.owner_exports', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.owner_exports');
        DB::statement('DROP TABLE core.owner_export_batches');
    }
};
