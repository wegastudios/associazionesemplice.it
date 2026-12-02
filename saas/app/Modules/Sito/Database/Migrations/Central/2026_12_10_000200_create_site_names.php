<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indirizzi di terzo livello dei siti (nome.associazionesemplice.it), nel database condiviso: i siti stanno nel
 * database dell'associazione e nessuna associazione vede le righe delle altre, ma il nome deve essere unico in tutto il
 * jolly. Un nome di un sito cancellato (released_at) resta bloccato 12 mesi, poi si può riprendere.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE core.site_names (
                name        text        PRIMARY KEY CHECK (name ~ '^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$'),
                org_id      uuid        NOT NULL REFERENCES core.orgs(id) ON DELETE CASCADE,
                site_id     uuid        NOT NULL,
                released_at timestamptz,
                created_at  timestamptz NOT NULL DEFAULT now()
            )
        SQL);
        DB::statement('CREATE INDEX site_names_org ON core.site_names (org_id)');
        OrgSchema::grant('core.site_names', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE core.site_names');
    }
};
