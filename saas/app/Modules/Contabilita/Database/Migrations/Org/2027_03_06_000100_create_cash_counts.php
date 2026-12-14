<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Verifiche del saldo dei conti (dal plugin, tabella cash_counts): il saldo reale contato o letto sull'estratto conto, quello
 * del gestionale alla stessa data, la differenza e, se l'associazione l'ha chiesta, la rettifica registrata in prima nota.
 * Si aggiungono e basta: una verifica non si modifica.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.cash_counts (
                org_id            uuid        NOT NULL REFERENCES app.orgs(id),
                id                uuid        NOT NULL,
                account_id        uuid        NOT NULL,
                count_date        date        NOT NULL,
                counted_cents     bigint      NOT NULL CHECK (counted_cents BETWEEN -100000000000 AND 100000000000),
                expected_cents    bigint      NOT NULL,
                difference_cents  bigint      NOT NULL,
                adjustment_tx_id  uuid,
                notes             text        CHECK (length(notes) <= 255),
                created_by        uuid,
                created_at        timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, account_id) REFERENCES app.accounts(org_id, id),
                FOREIGN KEY (org_id, adjustment_tx_id) REFERENCES app.transactions(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX cash_counts_account ON app.cash_counts (org_id, account_id, count_date)');
        DB::statement('CREATE INDEX cash_counts_adjustment ON app.cash_counts (org_id, adjustment_tx_id) WHERE adjustment_tx_id IS NOT NULL');
        OrgSchema::isolate('app.cash_counts');
        OrgSchema::grant('app.cash_counts', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.cash_counts');
    }
};
