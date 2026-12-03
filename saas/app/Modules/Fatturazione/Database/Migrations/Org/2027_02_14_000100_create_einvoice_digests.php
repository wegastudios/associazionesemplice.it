<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registro delle impronte (SHA-256) di ciò che la legge chiede di conservare: XML emessi, XML ricevuti e ricevute dello SDI.
 * Solo in aggiunta: nemmeno il proprietario modifica o cancella una riga senza prima togliere il trigger. Serve a provare,
 * anche anni dopo, che un file non è cambiato da quando è stato registrato (e all'esportazione con indice per il servizio
 * di conservazione dell'Agenzia delle Entrate). `source`: issued = XML emesso, received = XML ricevuto, receipt = passaggio/ricevuta SDI.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.einvoice_digests (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                source      text        NOT NULL CHECK (source IN ('issued', 'received', 'receipt')),
                ref_id      uuid        NOT NULL,
                name        text        NOT NULL CHECK (length(name) <= 200),
                sha256      text        NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$'),
                captured_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, source, ref_id)
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE FUNCTION app.einvoice_digests_reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Il registro delle impronte delle fatture è solo in aggiunta';
            END
            $$
        SQL);
        DB::statement('CREATE TRIGGER einvoice_digests_append_only BEFORE UPDATE OR DELETE ON app.einvoice_digests FOR EACH ROW EXECUTE FUNCTION app.einvoice_digests_reject_change()');
        OrgSchema::isolate('app.einvoice_digests');
        OrgSchema::grant('app.einvoice_digests', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.einvoice_digests');
        DB::statement('DROP FUNCTION app.einvoice_digests_reject_change()');
    }
};
