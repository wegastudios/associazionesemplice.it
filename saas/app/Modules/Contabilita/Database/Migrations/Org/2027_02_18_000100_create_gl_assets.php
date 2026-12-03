<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Partita doppia, fase F3: il registro dei cespiti. Le quote di ammortamento si ricavano ogni anno e non si salvano.
 * `tx_id`: la spesa della prima nota con cui si è comprato il bene (si porta sul conto del bene invece che sul costo);
 * vuoto per un bene comprato prima di usare il gestionale, con `prior_cents` di ammortamento già fatto.
 * `rate_bp`: aliquota in centesimi di punto; `half_first`: quota a metà nell'anno d'acquisto.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.gl_assets (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL DEFAULT gen_random_uuid(),
                name        text        NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
                kind        text        NOT NULL CHECK (kind ~ '^[a-z_]{1,30}$'),
                account     text        NOT NULL CHECK (account IN ('SP.B.I', 'SP.B.II')),
                cost_code   text        NOT NULL CHECK (length(cost_code) <= 24),
                cost_cents  bigint      NOT NULL CHECK (cost_cents > 0 AND cost_cents <= 100000000000),
                prior_cents bigint      NOT NULL DEFAULT 0 CHECK (prior_cents >= 0 AND prior_cents <= cost_cents),
                acquired_on date        NOT NULL,
                rate_bp     integer     NOT NULL CHECK (rate_bp BETWEEN 1 AND 10000),
                half_first  boolean     NOT NULL DEFAULT true,
                tx_id       uuid,
                disposed_on date        CHECK (disposed_on >= acquired_on),
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, tx_id) REFERENCES app.transactions(org_id, id)
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX gl_assets_tx ON app.gl_assets (org_id, tx_id) WHERE tx_id IS NOT NULL');
        OrgSchema::isolate('app.gl_assets');
        OrgSchema::grant('app.gl_assets', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.gl_assets');
    }
};
