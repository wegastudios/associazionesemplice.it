<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Inventario dei beni dell'associazione e prestiti a soci e volontari (dal plugin: items, loans). È un registro: non c'entra
 * con le risorse prenotabili (sale e attrezzature da prenotare). Il codice del bene è unico tra i beni non cancellati.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.inventory_items (
                org_id       uuid        NOT NULL REFERENCES app.orgs(id),
                id           uuid        NOT NULL,
                name         text        NOT NULL CHECK (length(name) BETWEEN 1 AND 190),
                category     text        NOT NULL DEFAULT '' CHECK (length(category) <= 80),
                code         text        CHECK (length(code) BETWEEN 1 AND 60),
                quantity     integer     NOT NULL DEFAULT 1 CHECK (quantity BETWEEN 1 AND 100000),
                state        text        NOT NULL DEFAULT 'good' CHECK (state IN ('good', 'worn', 'broken', 'lost', 'retired')),
                location     text        NOT NULL DEFAULT '' CHECK (length(location) <= 190),
                value_cents  bigint      CHECK (value_cents >= 0),
                purchased_on date,
                notes        text        NOT NULL DEFAULT '' CHECK (length(notes) <= 3000),
                created_at   timestamptz NOT NULL DEFAULT now(),
                updated_at   timestamptz NOT NULL DEFAULT now(),
                deleted_at   timestamptz,
                PRIMARY KEY (org_id, id)
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX inventory_items_code ON app.inventory_items (org_id, code) WHERE code IS NOT NULL AND deleted_at IS NULL');
        DB::statement('CREATE INDEX inventory_items_category ON app.inventory_items (org_id, category, name)');
        OrgSchema::isolate('app.inventory_items');
        OrgSchema::grant('app.inventory_items', ['SELECT', 'INSERT', 'UPDATE']);

        DB::statement(<<<'SQL'
            CREATE TABLE app.inventory_loans (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                item_id     uuid        NOT NULL,
                person_id   uuid        NOT NULL,
                quantity    integer     NOT NULL CHECK (quantity >= 1),
                lent_on     date        NOT NULL,
                due_on      date        NOT NULL,
                returned_on date,
                notes_out   text        NOT NULL DEFAULT '' CHECK (length(notes_out) <= 255),
                notes_in    text        NOT NULL DEFAULT '' CHECK (length(notes_in) <= 255),
                created_by  uuid,
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, item_id)   REFERENCES app.inventory_items(org_id, id),
                FOREIGN KEY (org_id, person_id) REFERENCES app.people(org_id, id),
                CHECK (due_on >= lent_on),
                CHECK (returned_on IS NULL OR returned_on >= lent_on)
            )
        SQL);
        DB::statement('CREATE INDEX inventory_loans_item ON app.inventory_loans (org_id, item_id) WHERE returned_on IS NULL');
        DB::statement('CREATE INDEX inventory_loans_item_all ON app.inventory_loans (org_id, item_id, lent_on)');
        DB::statement('CREATE INDEX inventory_loans_person ON app.inventory_loans (org_id, person_id)');
        OrgSchema::isolate('app.inventory_loans');
        OrgSchema::grant('app.inventory_loans', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.inventory_loans');
        DB::statement('DROP TABLE app.inventory_items');
    }
};
