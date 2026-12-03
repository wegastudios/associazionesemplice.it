<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 5 per mille (add-on Fiscale, dal plugin FivePerMille): un contributo per anno di imposta, con l'accredito, il
 * rendiconto sull'utilizzo (data e testo), la trasmissione all'amministrazione (se dovuta) e la pubblicazione sul sito.
 * L'incasso vero sta in prima nota: qui c'è il registro degli adempimenti (D.P.C.M. 23 luglio 2020, art. 16).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.five_per_mille (
                org_id        uuid        NOT NULL REFERENCES app.orgs(id),
                id            uuid        NOT NULL,
                tax_year      smallint    NOT NULL CHECK (tax_year BETWEEN 2006 AND 2100),
                amount_cents  bigint      NOT NULL CHECK (amount_cents BETWEEN 1 AND 10000000000),
                choices       integer     NOT NULL DEFAULT 0 CHECK (choices BETWEEN 0 AND 1000000),
                received_on   date        NOT NULL,
                reported_on   date,
                report_notes  text        CHECK (length(report_notes) <= 5000),
                sent_on       date,
                published_on  date,
                published_url text        CHECK (length(published_url) <= 500),
                created_by    uuid,
                created_at    timestamptz NOT NULL DEFAULT now(),
                updated_at    timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, tax_year),
                CHECK ((reported_on IS NULL) = (report_notes IS NULL)),
                CHECK (sent_on IS NULL OR reported_on IS NOT NULL),
                CHECK (published_on IS NULL OR reported_on IS NOT NULL)
            )
        SQL);
        OrgSchema::isolate('app.five_per_mille');
        OrgSchema::grant('app.five_per_mille', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.five_per_mille');
    }
};
