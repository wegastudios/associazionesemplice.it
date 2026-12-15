<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Testi personalizzati dell'associazione (dal plugin, TextsEngine): una riga per testo cambiato. La chiave è quella del
 * catalogo (resources/testi/catalogo.json); senza riga vale il testo di partenza. Ripristinare un testo cancella la riga.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.custom_texts (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                key        text        NOT NULL CHECK (key ~ '^[a-z0-9_]+(\.[a-z0-9_]+)+$' AND length(key) <= 80),
                text       text        NOT NULL CHECK (length(text) BETWEEN 1 AND 600),
                updated_by uuid,
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, key)
            )
        SQL);
        OrgSchema::isolate('app.custom_texts');
        OrgSchema::grant('app.custom_texts', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.custom_texts');
    }
};
