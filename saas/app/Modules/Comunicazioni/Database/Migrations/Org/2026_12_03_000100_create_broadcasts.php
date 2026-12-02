<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Comunicazioni a gruppi (add-on Comunicazioni, dal Broadcasts del plugin).
 * - app.broadcasts: una comunicazione (oggetto, testo, gruppo di destinatari, totali).
 * - app.broadcast_recipients: un destinatario per riga, solo l'identificativo della persona: l'indirizzo si ricava al
 *   momento dell'invio e non si copia qui (si cancellano dopo 24 mesi dalla fine dell'invio, i totali restano).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.broadcasts (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL,
                subject       text        NOT NULL CHECK (length(subject) BETWEEN 1 AND 120),
                body          text        NOT NULL CHECK (length(body) BETWEEN 1 AND 5000),
                audience      text        NOT NULL CHECK (audience ~ '^[a-z_]{1,40}$'),
                audience_ref  uuid,
                audience_date date,
                status        text        NOT NULL DEFAULT 'sending' CHECK (status IN ('sending', 'done')),
                total         integer     NOT NULL DEFAULT 0 CHECK (total >= 0),
                sent          integer     NOT NULL DEFAULT 0 CHECK (sent >= 0),
                failed        integer     NOT NULL DEFAULT 0 CHECK (failed >= 0),
                no_email      integer     NOT NULL DEFAULT 0 CHECK (no_email >= 0),
                created_by    uuid,
                created_at    timestamptz NOT NULL DEFAULT now(),
                finished_at   timestamptz,
                PRIMARY KEY (org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX broadcasts_recent ON app.broadcasts (org_id, created_at DESC)');
        OrgSchema::isolate('app.broadcasts');
        OrgSchema::grant('app.broadcasts', ['SELECT', 'INSERT', 'UPDATE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.broadcast_recipients (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                broadcast_id uuid        NOT NULL,
                person_id    uuid        NOT NULL,
                status       text        NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'sent', 'failed')),
                error        text        CHECK (length(error) <= 240),
                sent_at      timestamptz,
                PRIMARY KEY (org_id, broadcast_id, person_id),
                FOREIGN KEY (org_id, broadcast_id) REFERENCES app.broadcasts(org_id, id),
                FOREIGN KEY (org_id, person_id)    REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX broadcast_recipients_person ON app.broadcast_recipients (org_id, person_id)');
        OrgSchema::isolate('app.broadcast_recipients');
        OrgSchema::grant('app.broadcast_recipients', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }
};
