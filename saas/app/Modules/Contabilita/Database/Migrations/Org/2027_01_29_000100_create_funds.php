<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fondi per i rimborsi ai volontari (dal plugin, FundService, passo E1). Un fondo raccoglie la parte di ogni incasso di
 * un'attività destinata al referente, o somme messe da parte a mano. Le voci (`fund_entries`) sono solo in aggiunta: si
 * accantona (`share`), si libera (`release`), si liquida (`payout`); le quote di un incasso stornato non contano nel saldo.
 * Come la prima nota, in un anno fiscale chiuso (quello della data della voce) non si scrive: lo controlla il database. Le voci non si modificano né si cancellano (solo la cancellazione definitiva dell'associazione).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.funds (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                name        text        NOT NULL CHECK (length(name) BETWEEN 1 AND 200),
                activity_id uuid,
                person_id   uuid,
                created_by  uuid,
                created_at  timestamptz NOT NULL DEFAULT now(),
                closed_at   timestamptz,
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, activity_id) REFERENCES app.activities(org_id, id),
                FOREIGN KEY (org_id, person_id)   REFERENCES app.people(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX funds_activity ON app.funds (org_id, activity_id)');
        DB::statement('CREATE INDEX funds_person ON app.funds (org_id, person_id)');
        // Un solo fondo aperto per attività: due incassi insieme non ne creano due.
        DB::statement('CREATE UNIQUE INDEX funds_one_open_per_activity ON app.funds (org_id, activity_id) WHERE closed_at IS NULL AND activity_id IS NOT NULL');
        OrgSchema::isolate('app.funds');
        OrgSchema::grant('app.funds', ['SELECT', 'INSERT']);
        DB::statement('GRANT UPDATE (closed_at, name) ON app.funds TO '.OrgSchema::appRole());

        DB::statement(<<<'SQL'
            CREATE TABLE app.fund_entries (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                fund_id     uuid        NOT NULL,
                kind        text        NOT NULL CHECK (kind IN ('share', 'release', 'payout')),
                cents       bigint      NOT NULL DEFAULT 0 CHECK (cents BETWEEN 0 AND 100000000000),
                coins       integer     NOT NULL DEFAULT 0 CHECK (coins BETWEEN 0 AND 100000000),
                tx_id       uuid,
                entry_date  date        NOT NULL,
                note        text        CHECK (length(note) <= 255),
                created_by  uuid,
                created_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                FOREIGN KEY (org_id, fund_id)     REFERENCES app.funds(org_id, id),
                FOREIGN KEY (org_id, tx_id)       REFERENCES app.transactions(org_id, id),
                CHECK (cents > 0 OR coins > 0)
            )
        SQL);
        DB::statement('CREATE INDEX fund_entries_fund ON app.fund_entries (org_id, fund_id)');
        DB::statement('CREATE INDEX fund_entries_tx ON app.fund_entries (org_id, tx_id) WHERE tx_id IS NOT NULL');
        DB::statement('CREATE INDEX fund_entries_date ON app.fund_entries (org_id, entry_date)');
        OrgSchema::isolate('app.fund_entries');
        OrgSchema::grant('app.fund_entries', ['SELECT', 'INSERT']);

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION app.fund_entry_guard() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                fy app.fiscal_years%ROWTYPE;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF current_setting('app.purging', true) = OLD.org_id::text AND session_user = current_user THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'Le voci dei fondi non si cancellano.';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Le voci dei fondi non si modificano.';
                END IF;
                SELECT * INTO fy FROM app.fiscal_years WHERE org_id = NEW.org_id AND NEW.entry_date BETWEEN starts_on AND ends_on;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'La data della voce non appartiene a nessun anno fiscale.';
                END IF;
                IF fy.status <> 'open' THEN
                    RAISE EXCEPTION 'L''anno fiscale % è chiuso: per modificarlo va riaperto.', fy.year;
                END IF;
                RETURN NEW;
            END
            $$;
            CREATE TRIGGER fund_entries_guard BEFORE INSERT OR UPDATE OR DELETE ON app.fund_entries
                FOR EACH ROW EXECUTE FUNCTION app.fund_entry_guard();
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.fund_entries');
        DB::statement('DROP FUNCTION app.fund_entry_guard()');
        DB::statement('DROP TABLE app.funds');
    }
};
