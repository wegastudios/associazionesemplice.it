<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AI con la propria chiave (add-on gratuito «site_byok»): il fornitore scelto dall'associazione, il modello e la chiave,
 * cifrata con la chiave dell'associazione come quelle di SMS e newsletter. Il contatore mensile della chiave propria
 * (tetto tecnico antiabuso) sta accanto a quello delle rigenerazioni incluse.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE sites.ai_keys (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                provider    text        NOT NULL CHECK (provider ~ '^[a-z]{2,20}$'),
                model       text        NOT NULL CHECK (length(model) BETWEEN 1 AND 80),
                config_enc  bytea,
                created_at  timestamptz NOT NULL DEFAULT now(),
                updated_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id)
            )
        SQL);
        OrgSchema::isolate('sites.ai_keys');
        OrgSchema::grant('sites.ai_keys', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement('ALTER TABLE sites.ai_usage ADD COLUMN byok_used integer NOT NULL DEFAULT 0 CHECK (byok_used >= 0)');
    }
};
