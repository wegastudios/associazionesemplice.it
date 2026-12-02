<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fattura elettronica (add-on «einvoice»).
 *
 * - app.einvoices: una fattura per riga. Il numero progressivo (`seq`) è per associazione, anno e tipo di documento
 *   (fatture e note di credito hanno numerazioni separate). `invoice` è la fotografia dei dati; `xml` si scrive una sola
 *   volta, all'emissione, e da lì la fattura non cambia più: si corregge con una nota di credito.
 * - app.einvoice_events: ricevute e passaggi (invio, consegna, scarto…), a sola aggiunta.
 * - app.einvoice_entries: quota dell'anno solare. `topup` = ricarica (scade a fine anno solare), `sent` = una fattura
 *   inviata. La quota compresa nel pacchetto arriva dai diritti del portale, non da qui.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.einvoices (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                year         smallint    NOT NULL CHECK (year BETWEEN 2020 AND 2100),
                type         text        NOT NULL CHECK (type IN ('TD01', 'TD04')),
                seq          integer     CHECK (seq >= 1),
                number       text        CHECK (length(number) <= 20),
                issue_date   date        NOT NULL,
                status       text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'issued', 'queued', 'sent', 'delivered', 'undelivered', 'accepted', 'refused', 'rejected', 'impossible')),
                total_cents  integer     NOT NULL DEFAULT 0,
                invoice      jsonb       NOT NULL,
                file_name    text        CHECK (length(file_name) <= 60),
                xml          text,
                bridge_id    text        CHECK (length(bridge_id) <= 120),
                last_error   text        CHECK (length(last_error) <= 1000),
                related_id   uuid,
                created_by   uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                updated_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, year, type, seq),
                FOREIGN KEY (org_id, related_id) REFERENCES app.einvoices(org_id, id),
                CHECK ((status = 'draft') = (seq IS NULL AND xml IS NULL))
            )
        SQL);
        DB::statement('CREATE INDEX einvoices_recent ON app.einvoices (org_id, created_at)');
        DB::statement('CREATE INDEX einvoices_related ON app.einvoices (org_id, related_id)');
        OrgSchema::isolate('app.einvoices');
        OrgSchema::grant('app.einvoices', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.einvoice_events (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                einvoice_id  uuid        NOT NULL,
                kind         text        NOT NULL CHECK (length(kind) <= 30),
                detail       text        NOT NULL DEFAULT '' CHECK (length(detail) <= 2000),
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, einvoice_id) REFERENCES app.einvoices(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX einvoice_events_invoice ON app.einvoice_events (org_id, einvoice_id, created_at)');
        OrgSchema::isolate('app.einvoice_events');
        OrgSchema::grant('app.einvoice_events', ['SELECT', 'INSERT']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.einvoice_entries (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                year         smallint    NOT NULL CHECK (year BETWEEN 2020 AND 2100),
                kind         text        NOT NULL CHECK (kind IN ('topup', 'sent')),
                delta        integer     NOT NULL CHECK ((kind = 'topup' AND delta > 0) OR (kind = 'sent' AND delta = -1)),
                einvoice_id  uuid,
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, einvoice_id) REFERENCES app.einvoices(org_id, id),
                CHECK ((kind = 'sent') = (einvoice_id IS NOT NULL))
            )
        SQL);
        DB::statement("CREATE UNIQUE INDEX einvoice_entries_sent_once ON app.einvoice_entries (org_id, einvoice_id) WHERE kind = 'sent'");
        DB::statement('CREATE INDEX einvoice_entries_year ON app.einvoice_entries (org_id, year)');
        OrgSchema::isolate('app.einvoice_entries');
        OrgSchema::grant('app.einvoice_entries', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.einvoice_entries');
        DB::statement('DROP TABLE app.einvoice_events');
        DB::statement('DROP TABLE app.einvoices');
    }
};
