<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tessera nel telefono (Apple Wallet e Google Wallet): una riga per associazione. Certificati pubblici in chiaro;
 * le due chiavi private stanno solo cifrate. Nessuna associazione cambia finché non carica i propri certificati e accende la funzione.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.wallet_settings (
                org_id          uuid        NOT NULL REFERENCES app.orgs(id),
                id              uuid        NOT NULL,
                apple_pass_type text        CHECK (length(apple_pass_type) <= 190),
                apple_team      text        CHECK (length(apple_team) <= 40),
                apple_cert_pem  text        CHECK (length(apple_cert_pem) <= 20000),
                apple_wwdr_pem  text        CHECK (length(apple_wwdr_pem) <= 20000),
                apple_expires   date,
                apple_key_enc   bytea,
                google_issuer   text        CHECK (length(google_issuer) <= 40),
                google_email    text        CHECK (length(google_email) <= 190),
                google_key_enc  bytea,
                created_at      timestamptz NOT NULL DEFAULT now(),
                updated_at      timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id)
            )
        SQL);
        OrgSchema::isolate('app.wallet_settings');
        OrgSchema::grant('app.wallet_settings', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.wallet_settings');
    }
};
