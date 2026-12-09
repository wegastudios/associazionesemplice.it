<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deleghe scritte dal socio con un nome digitato a mano che non corrisponde a un socio con diritto di voto: la segreteria
 * le controlla e, se serve, registra la delega vera. Una per socio e assemblea.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.assembly_proxy_requests (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                assembly_id  uuid        NOT NULL,
                delegator_id uuid        NOT NULL,
                delegate_text text       NOT NULL CHECK (length(delegate_text) BETWEEN 1 AND 120),
                created_at   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, assembly_id, delegator_id),
                FOREIGN KEY (org_id, assembly_id)  REFERENCES app.assemblies(org_id, id),
                FOREIGN KEY (org_id, delegator_id) REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX assembly_proxy_requests_delegator ON app.assembly_proxy_requests (org_id, delegator_id)');
        OrgSchema::isolate('app.assembly_proxy_requests');
        OrgSchema::grant('app.assembly_proxy_requests', ['SELECT', 'INSERT', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.assembly_proxy_requests');
    }
};
