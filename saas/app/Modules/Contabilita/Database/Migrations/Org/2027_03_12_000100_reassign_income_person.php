<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Cedi il posto» (dal plugin, ActivityService::transfer_booking): gli incassi vivi di un posto passano alla persona che lo
 * riceve, con una nota in coda alla descrizione.
 *
 * L'app continua a non poter cambiare la persona di un movimento: lo fa solo app.reassign_income_person, e la guardia
 * accetta solo questo cambio, su un incasso non annullato di un anno fiscale aperto: la persona, e la descrizione di prima
 * con la nota in coda, tagliata a 255 caratteri. Chi ha pagato resta chi ha pagato (scelta di Luca del 15/12/2026): se il
 * pagante è vuoto si scrive la persona di prima, così ricevuta e attestazione annuale restano a lei e chi riceve il posto è
 * solo partecipante. Se il posto torna a chi ha pagato il pagante torna vuoto, come in ogni incasso pagato per sé. Importi, date e ricevuta non cambiano.
 *
 * Nessun dato già registrato cambia: una funzione nuova e un ramo in più nella guardia.
 */
return new class extends Migration
{
    private const ANCHOR = '-- UPDATE: la ricevuta emessa dopo';

    private const BRANCH = <<<'SQL'
                -- Posto ceduto (app.reassign_income_person): cambiano la persona e la nota in coda alla descrizione; il pagante vuoto diventa la persona di prima. Nient'altro.
                IF OLD.voided_at IS NULL AND NEW.voided_at IS NULL AND NEW.type = 'income'
                   AND NEW.person_id IS NOT NULL AND NEW.person_id IS DISTINCT FROM OLD.person_id
                   AND coalesce(current_setting('app.reassigning_note', true), '') <> ''
                   AND NEW.description = left(OLD.description || current_setting('app.reassigning_note', true), 255)
                   AND NEW.payer_person_id IS NOT DISTINCT FROM nullif(coalesce(OLD.payer_person_id, OLD.person_id), NEW.person_id)
                   AND (to_jsonb(NEW) - 'person_id' - 'payer_person_id' - 'description') = (to_jsonb(OLD) - 'person_id' - 'payer_person_id' - 'description') THEN
                    RETURN NEW;
                END IF;

        SQL;

    public function up(): void
    {
        $guard = self::guard();
        if (! str_contains($guard, self::ANCHOR)) {
            throw new RuntimeException('transaction_guard: punto di inserimento non trovato.');
        }
        self::exec(str_replace(self::ANCHOR, self::BRANCH.self::ANCHOR, $guard));

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION app.reassign_income_person(p_ids uuid[], p_person uuid, p_note text) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                org uuid := NULLIF(current_setting('app.org_id', true), '')::uuid;
                n integer;
            BEGIN
                IF p_person IS NULL OR coalesce(btrim(p_note), '') = '' THEN
                    RAISE EXCEPTION 'Per cambiare la persona di un incasso servono la persona e la nota.';
                END IF;
                PERFORM set_config('app.reassigning_note', ' ' || btrim(p_note), true);
                UPDATE app.transactions SET payer_person_id = nullif(coalesce(payer_person_id, person_id), p_person), person_id = p_person, description = left(description || ' ' || btrim(p_note), 255)
                WHERE org_id = org AND id = ANY (p_ids) AND type = 'income' AND voided_at IS NULL AND person_id IS DISTINCT FROM p_person;
                GET DIAGNOSTICS n = ROW_COUNT;
                PERFORM set_config('app.reassigning_note', '', true);

                RETURN n;
            END
            $$;
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION app.reassign_income_person(uuid[], uuid, text) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION app.reassign_income_person(uuid[], uuid, text) TO '.OrgSchema::appRole());
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION app.reassign_income_person(uuid[], uuid, text)');
        self::exec(str_replace(self::BRANCH, '', self::guard()));
    }

    /** La funzione riscritta a partire dal testo letto dal database: non è un testo fisso, va diretta al PDO. */
    private static function exec(string $sql): void
    {
        DB::connection()->getPdo()->exec($sql);
    }

    /** La definizione attuale della funzione, così com'è nel database (l'ultima migrazione che l'ha scritta). */
    private static function guard(): string
    {
        $def = DB::scalar("SELECT pg_get_functiondef('app.transaction_guard()'::regprocedure)");

        return is_string($def) ? $def : throw new RuntimeException('transaction_guard non trovata.');
    }
};
