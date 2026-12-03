<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Notifiche push dell'area soci. Chiavi VAPID: una coppia per associazione (la privata solo cifrata, mai nei log).
 * Dispositivi: una riga per browser o telefono di un socio; indirizzo e chiavi del dispositivo stanno cifrati, in chiaro
 * resta solo l'impronta dell'indirizzo (per riconoscere lo stesso dispositivo). Nessuna associazione cambia finché non accende le notifiche.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.push_keys (
                org_id          uuid        NOT NULL REFERENCES app.orgs(id),
                id              uuid        NOT NULL,
                public_key      text        NOT NULL CHECK (length(public_key) BETWEEN 80 AND 100),
                private_key_enc bytea       NOT NULL,
                created_at      timestamptz NOT NULL DEFAULT now(),
                updated_at      timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id)
            )
        SQL);
        OrgSchema::isolate('app.push_keys');
        OrgSchema::grant('app.push_keys', ['SELECT', 'INSERT', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.push_subscriptions (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL,
                person_id     uuid        NOT NULL,
                endpoint_hash text        NOT NULL CHECK (length(endpoint_hash) = 64),
                sub_enc       bytea       NOT NULL,
                ua            text        CHECK (length(ua) <= 190),
                failures      integer     NOT NULL DEFAULT 0 CHECK (failures BETWEEN 0 AND 100),
                last_ok_at    timestamptz,
                created_at    timestamptz NOT NULL DEFAULT now(),
                updated_at    timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, endpoint_hash),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX push_subscriptions_person ON app.push_subscriptions (org_id, person_id)');
        OrgSchema::isolate('app.push_subscriptions');
        OrgSchema::grant('app.push_subscriptions', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.push_subscriptions');
        DB::statement('DROP TABLE app.push_keys');
    }
};
