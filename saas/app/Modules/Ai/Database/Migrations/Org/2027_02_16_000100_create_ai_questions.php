<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cronologia delle domande sui dati (saas/docs/AI.md): la domanda (cifrata: l'operatore potrebbe scriverci un nome), la
 * metrica scelta, i parametri e la tabella di numeri aggregati. Solo l'operatore che l'ha fatta la vede e la cancella;
 * dopo saas.ai_questions.keep_days giorni si cancella da sola.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.ai_questions (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL,
                user_id       uuid        NOT NULL,
                question_enc  bytea,
                metric        text        CHECK (metric IS NULL OR metric ~ '^[a-z_]+(\.[a-z_]+)+$'),
                params        jsonb       NOT NULL DEFAULT '{}'::jsonb,
                answer        jsonb       NOT NULL DEFAULT '{}'::jsonb,
                created_at    timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX ai_questions_user ON app.ai_questions (org_id, user_id, created_at DESC)');
        DB::statement('CREATE INDEX ai_questions_age ON app.ai_questions (created_at)');
        OrgSchema::isolate('app.ai_questions');
        OrgSchema::grant('app.ai_questions', ['SELECT', 'INSERT', 'DELETE']);
    }
};
