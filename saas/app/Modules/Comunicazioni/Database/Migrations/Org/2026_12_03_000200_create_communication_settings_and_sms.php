<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * - app.communication_settings: una riga per associazione, con il fornitore di SMS e di newsletter scelti. Le chiavi del
 *   fornitore stanno in un unico blocco cifrato (`*_config_enc`): non tornano mai al browser.
 * - Le comunicazioni a gruppi (app.broadcasts) diventano di due canali: email e SMS. Per gli SMS si contano i pezzi
 *   (un messaggio lungo ne occupa più d'uno) e i tentativi di ogni destinatario.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.communication_settings (
                org_id                uuid        NOT NULL REFERENCES app.orgs(id),
                id                    uuid        NOT NULL,
                sms_provider          text        CHECK (sms_provider ~ '^[a-z]{2,20}$'),
                sms_sender            text        CHECK (length(sms_sender) <= 15),
                sms_config_enc        bytea,
                newsletter_provider   text        CHECK (newsletter_provider ~ '^[a-z]{2,20}$'),
                newsletter_list       text        CHECK (length(newsletter_list) <= 100),
                newsletter_config_enc bytea,
                created_at            timestamptz NOT NULL DEFAULT now(),
                updated_at            timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id)
            )
        SQL);
        OrgSchema::isolate('app.communication_settings');
        OrgSchema::grant('app.communication_settings', ['SELECT', 'INSERT', 'UPDATE']);

        DB::statement("ALTER TABLE app.broadcasts ADD COLUMN channel text NOT NULL DEFAULT 'email' CHECK (channel IN ('email', 'sms'))");
        DB::statement('ALTER TABLE app.broadcasts ADD COLUMN parts integer NOT NULL DEFAULT 0 CHECK (parts >= 0)');
        DB::statement('ALTER TABLE app.broadcast_recipients ADD COLUMN parts integer NOT NULL DEFAULT 0 CHECK (parts >= 0)');
        DB::statement('ALTER TABLE app.broadcast_recipients ADD COLUMN attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0)');
        DB::statement('CREATE INDEX broadcasts_channel_recent ON app.broadcasts (org_id, channel, created_at DESC)');
    }
};
