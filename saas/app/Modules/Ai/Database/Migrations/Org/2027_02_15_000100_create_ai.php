<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Livello AI condiviso (saas/docs/AI.md, decisione del titolare del 3/12/2026): la chiave dell'associazione vale per tutte
 * le funzioni AI, non solo per il Sito.
 * - app.ai_keys: fornitore, modello e chiave cifrata con la chiave dell'associazione (prima sites.ai_keys).
 * - app.ai_usage: richieste del mese per scopo, con il tetto tecnico (prima la colonna sites.ai_usage.byok_used).
 *
 * La funzione era spenta ovunque: sites.ai_keys si toglie solo se è vuota. Una chiave già salvata non si copia (la cifratura
 * legata alla riga non vale in un'altra tabella): resta dov'è e va reinserita nella pagina nuova.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.ai_keys (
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
        OrgSchema::isolate('app.ai_keys');
        OrgSchema::grant('app.ai_keys', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.ai_usage (
                org_id   uuid    NOT NULL REFERENCES app.orgs(id),
                id       uuid    NOT NULL,
                month    date    NOT NULL CHECK (month = date_trunc('month', month)::date),
                purpose  text    NOT NULL CHECK (purpose ~ '^[a-z_]{1,30}$'),
                used     integer NOT NULL DEFAULT 0 CHECK (used >= 0),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, month, purpose)
            )
        SQL);
        OrgSchema::isolate('app.ai_usage');
        OrgSchema::grant('app.ai_usage', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement('ALTER TABLE sites.ai_usage DROP COLUMN byok_used');
        // Con la RLS forzata il proprietario vedrebbe zero righe: per contarle davvero la si toglie un momento.
        DB::statement('ALTER TABLE sites.ai_keys NO FORCE ROW LEVEL SECURITY');
        if (DB::table('sites.ai_keys')->count() === 0) {
            DB::statement('DROP TABLE sites.ai_keys');
        } else {
            DB::statement('ALTER TABLE sites.ai_keys FORCE ROW LEVEL SECURITY');
        }
    }
};
