<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moneta interna dell'associazione (AssoCrediti, dal plugin: Credits, CreditRules). Il saldo di un socio è sempre la somma
 * dei suoi movimenti, mai un numero memorizzato; i movimenti non si cambiano e non si cancellano.
 *
 * - app.credit_entries: acquisto (buy), spesa (spend), restituzione (refund), rettifica a mano (adjust), con il riferimento
 *   a ciò che li ha causati (ref_type/ref_id);
 * - app.credit_packs: i pacchetti in vendita, «quantità = prezzo in euro», al massimo 12 (lo controlla la regola).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.credit_entries (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                person_id   uuid        NOT NULL,
                delta       integer     NOT NULL CHECK (delta <> 0 AND delta BETWEEN -100000 AND 100000),
                kind        text        NOT NULL CHECK (kind IN ('buy', 'spend', 'refund', 'adjust')),
                label       text        NOT NULL DEFAULT '' CHECK (length(label) <= 190),
                ref_type    text        CHECK (length(ref_type) <= 16),
                ref_id      uuid,
                created_by  uuid,
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK ((kind IN ('buy', 'refund') AND delta > 0) OR (kind = 'spend' AND delta < 0) OR kind = 'adjust')
            )
        SQL);
        DB::statement('CREATE INDEX credit_entries_person ON app.credit_entries (org_id, person_id, created_at)');
        DB::statement('CREATE INDEX credit_entries_recent ON app.credit_entries (org_id, created_at)');
        OrgSchema::isolate('app.credit_entries');
        OrgSchema::grant('app.credit_entries', ['SELECT', 'INSERT']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.credit_packs (
                org_id       uuid    NOT NULL REFERENCES app.orgs(id),
                id           uuid    NOT NULL,
                credits      integer NOT NULL CHECK (credits BETWEEN 1 AND 100000),
                price_cents  integer NOT NULL CHECK (price_cents BETWEEN 1 AND 10000000),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, credits)
            )
        SQL);
        OrgSchema::isolate('app.credit_packs');
        OrgSchema::grant('app.credit_packs', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.credit_packs');
        DB::statement('DROP TABLE app.credit_entries');
    }
};
