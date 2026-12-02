<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * app.newsletter_sync: cosa abbiamo mandato alla lista del fornitore (Brevo, Mailchimp) per ogni persona: l'indirizzo
 * (cifrato: serve a toglierla anche se la persona cambia indirizzo o viene anonimizzata), l'impronta dei dati inviati e
 * l'esito. Una riga per persona.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.newsletter_sync (
                org_id     uuid        NOT NULL REFERENCES app.orgs(id),
                id         uuid        NOT NULL,
                person_id  uuid        NOT NULL,
                email_enc  bytea,
                hash       text        CHECK (length(hash) <= 64),
                status     text        NOT NULL CHECK (status IN ('subscribed', 'removed', 'error', 'remove_err')),
                error      text        CHECK (length(error) <= 240),
                synced_at  timestamptz NOT NULL DEFAULT now(),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, person_id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        OrgSchema::isolate('app.newsletter_sync');
        OrgSchema::grant('app.newsletter_sync', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }
};
