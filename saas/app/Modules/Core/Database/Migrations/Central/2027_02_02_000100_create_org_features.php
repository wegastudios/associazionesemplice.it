<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Interruttori delle funzioni per singola associazione (Core\Contracts\Features): nel database condiviso, così
 * l'associazione non li può cambiare; li scrive solo l'amministrazione della piattaforma. Nessuna riga = la funzione segue
 * il valore globale (la variabile d'ambiente): dopo il rilascio non cambia nulla.
 *
 * La funzione non ha un elenco chiuso nel database (solo il formato): l'elenco è l'enum Feature, e un interruttore futuro
 * si aggiunge lì senza migrazioni; una riga con una funzione sconosciuta si ignora.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.org_features (
                org_id     uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                feature    text        NOT NULL CHECK (feature ~ '^[a-z][a-z_]{1,39}$'),
                value      text        NOT NULL CHECK (value IN ('on', 'off', 'on_any_plan')),
                updated_by uuid        REFERENCES core.platform_staff(id),
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, feature)
            )
        SQL);
        DB::statement('CREATE INDEX org_features_updated_by ON core.org_features (updated_by) WHERE updated_by IS NOT NULL');
        OrgSchema::grant('core.org_features', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.org_features');
    }
};
