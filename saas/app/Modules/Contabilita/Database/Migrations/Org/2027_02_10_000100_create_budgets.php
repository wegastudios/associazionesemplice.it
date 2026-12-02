<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bilancio preventivo (add-on Tesoreria, dal plugin Budget). Un preventivo per anno fiscale, in preparazione o approvato,
 * con una voce per categoria di prima nota (entrata o uscita, importo previsto). Il consuntivo non si salva: si legge dalla
 * prima nota. Il preventivo di un anno fiscale chiuso non si modifica né si cancella (lo controlla anche il database);
 * l'anno può non esistere ancora (il preventivo si scrive prima che l'anno cominci).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE app.budgets (
                org_id      uuid        NOT NULL REFERENCES app.orgs(id),
                id          uuid        NOT NULL,
                year        smallint    NOT NULL CHECK (year BETWEEN 2000 AND 2100),
                title       text        NOT NULL CHECK (length(title) BETWEEN 1 AND 190),
                notes       text        NOT NULL DEFAULT '' CHECK (length(notes) <= 5000),
                status      text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'approved')),
                approved_on date,
                approved_by text        CHECK (length(approved_by) <= 255),
                created_by  uuid,
                created_at  timestamptz NOT NULL DEFAULT now(),
                updated_at  timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (org_id, id),
                UNIQUE (org_id, year),
                CHECK ((status = 'approved') = (approved_on IS NOT NULL))
            )
        SQL);
        DB::statement(<<<'SQL'
            CREATE TABLE app.budget_lines (
                org_id        uuid   NOT NULL REFERENCES app.orgs(id),
                budget_id     uuid   NOT NULL,
                category_id   uuid   NOT NULL,
                type          text   NOT NULL CHECK (type IN ('income', 'expense')),
                planned_cents bigint NOT NULL CHECK (planned_cents BETWEEN 1 AND 10000000000),
                notes         text   NOT NULL DEFAULT '' CHECK (length(notes) <= 255),
                PRIMARY KEY (org_id, budget_id, category_id),
                FOREIGN KEY (org_id, budget_id)   REFERENCES app.budgets(org_id, id) ON DELETE CASCADE,
                FOREIGN KEY (org_id, category_id) REFERENCES app.categories(org_id, id)
            )
        SQL);
        DB::statement('CREATE INDEX budget_lines_category_idx ON app.budget_lines (org_id, category_id)');

        // Anno fiscale chiuso = immodificabile (decisione del titolare): niente scritture sul preventivo né sulle sue voci.
        DB::statement(<<<'SQL'
            CREATE FUNCTION app.budgets_closed_year_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                y smallint;
            BEGIN
                -- La cancellazione dell'associazione (app.purging) e quella dei dati dell'add-on tolto da 12 mesi
                -- (app.addon_purge, BudgetAddOnData) tolgono anche i preventivi degli anni chiusi.
                IF TG_OP = 'DELETE' AND (COALESCE(current_setting('app.purging', true), '') = OLD.org_id::text
                   OR COALESCE(current_setting('app.addon_purge', true), '') = OLD.org_id::text || ':budget') THEN
                    RETURN OLD;
                END IF;
                IF TG_TABLE_NAME = 'budgets' THEN
                    IF TG_OP <> 'INSERT' AND EXISTS (SELECT 1 FROM app.fiscal_years f WHERE f.org_id = OLD.org_id AND f.year = OLD.year AND f.status = 'closed') THEN
                        RAISE EXCEPTION 'L''anno fiscale % è chiuso: il suo preventivo non si modifica.', OLD.year USING ERRCODE = 'check_violation';
                    END IF;
                    IF TG_OP <> 'DELETE' AND EXISTS (SELECT 1 FROM app.fiscal_years f WHERE f.org_id = NEW.org_id AND f.year = NEW.year AND f.status = 'closed') THEN
                        RAISE EXCEPTION 'L''anno fiscale % è chiuso: il suo preventivo non si modifica.', NEW.year USING ERRCODE = 'check_violation';
                    END IF;
                ELSE
                    SELECT b.year INTO y FROM app.budgets b WHERE b.org_id = COALESCE(NEW.org_id, OLD.org_id) AND b.id = COALESCE(NEW.budget_id, OLD.budget_id);
                    IF y IS NOT NULL AND EXISTS (SELECT 1 FROM app.fiscal_years f WHERE f.org_id = COALESCE(NEW.org_id, OLD.org_id) AND f.year = y AND f.status = 'closed') THEN
                        RAISE EXCEPTION 'L''anno fiscale % è chiuso: il suo preventivo non si modifica.', y USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN COALESCE(NEW, OLD);
            END $$
        SQL);
        DB::statement('CREATE TRIGGER budgets_closed_year BEFORE INSERT OR UPDATE OR DELETE ON app.budgets FOR EACH ROW EXECUTE FUNCTION app.budgets_closed_year_guard()');
        DB::statement('CREATE TRIGGER budget_lines_closed_year BEFORE INSERT OR UPDATE OR DELETE ON app.budget_lines FOR EACH ROW EXECUTE FUNCTION app.budgets_closed_year_guard()');

        OrgSchema::isolate('app.budgets');
        OrgSchema::isolate('app.budget_lines');
        OrgSchema::grant('app.budgets', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        OrgSchema::grant('app.budget_lines', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE app.budget_lines');
        DB::statement('DROP TABLE app.budgets');
        DB::statement('DROP FUNCTION app.budgets_closed_year_guard()');
    }
};
