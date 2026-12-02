<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add-on Sport (dal plugin: affiliations e body_cards): l'affiliazione dell'associazione a un ente (CONI/RAS, enti di
 * promozione sportiva) e le tessere dei soci presso l'ente. Una sola affiliazione per ente e stagione, una sola tessera
 * per persona, ente e stagione (tra quelle non tolte).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.sport_affiliations (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                body        text        NOT NULL CHECK (length(body) BETWEEN 1 AND 40),
                body_label  text        NOT NULL DEFAULT '' CHECK (length(body_label) <= 80),
                code        text        NOT NULL CHECK (length(btrim(code)) BETWEEN 1 AND 60),
                disciplines text        NOT NULL DEFAULT '' CHECK (length(disciplines) <= 190),
                season      text        NOT NULL CHECK (season ~ '^\d{4}(/\d{4})?$'),
                expires_on  date,
                cost_cents  bigint      CHECK (cost_cents BETWEEN 0 AND 100000000),
                deleted_at  timestamptz,
                created_at  timestamptz NOT NULL DEFAULT now(),
                updated_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id)
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX sport_affiliations_unique ON app.sport_affiliations (org_id, body, body_label, season) WHERE deleted_at IS NULL');
        OrgSchema::isolate('app.sport_affiliations');
        OrgSchema::grant('app.sport_affiliations', ['SELECT', 'INSERT', 'UPDATE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.sport_cards (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                person_id   uuid        NOT NULL,
                body        text        NOT NULL CHECK (length(body) BETWEEN 1 AND 40),
                body_label  text        NOT NULL DEFAULT '' CHECK (length(body_label) <= 80),
                card_number text        NOT NULL DEFAULT '' CHECK (length(card_number) <= 60),
                card_type   text        NOT NULL DEFAULT '' CHECK (length(card_type) <= 60),
                season      text        NOT NULL CHECK (season ~ '^\d{4}(/\d{4})?$'),
                issued_on   date,
                expires_on  date,
                cost_cents  bigint      CHECK (cost_cents BETWEEN 0 AND 100000000),
                deleted_at  timestamptz,
                created_at  timestamptz NOT NULL DEFAULT now(),
                updated_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK (issued_on IS NULL OR expires_on IS NULL OR expires_on >= issued_on)
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX sport_cards_unique ON app.sport_cards (org_id, person_id, body, body_label, season) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX sport_cards_season ON app.sport_cards (org_id, season, body) WHERE deleted_at IS NULL');
        OrgSchema::isolate('app.sport_cards');
        // DELETE: quando una persona viene eliminata le sue tessere si cancellano (come nel plugin).
        OrgSchema::grant('app.sport_cards', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.sport_cards');
        DB::statement('DROP TABLE app.sport_affiliations');
    }
};
