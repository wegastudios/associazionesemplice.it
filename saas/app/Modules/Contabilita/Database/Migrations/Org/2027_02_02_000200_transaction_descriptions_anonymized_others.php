<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «Elimina persona» (D2, seconda parte, dal plugin: PR 1413, Privacy::anonymize): il nome della persona eliminata si
 * toglie anche dalle descrizioni dei movimenti di ALTRE persone degli anni fiscali aperti (la restituzione intestata al
 * genitore con il nome del figlio). Nessun permesso nuovo: basta UPDATE su `description` della migrazione precedente.
 *
 * La guardia ammette questo secondo caso solo se il database può verificare il risultato da solo: cambia soltanto la
 * descrizione; il movimento non ha una ricevuta emessa; sono impostati `app.anonymizing` (id della persona, non vuoto) e
 * `app.anonymizing_name` (le forme del nome come array JSON di stringhe, per esempio ["Anna Verdi","Verdi Anna"]); ogni
 * forma è fatta di parole separate da un solo spazio ed è lunga almeno 5 caratteri (come il plugin: un nome più corto
 * si cerca solo nei movimenti della persona, primo caso) e uguale, senza distinguere maiuscole e minuscole, a «Nome
 * Cognome» o «Cognome Nome» della persona di `app.anonymizing` letta da app.people (stessa associazione, spazi ridotti a
 * uno: l'eliminazione cambia le descrizioni prima di togliere il nome dalla scheda); la nuova descrizione è ESATTAMENTE quella che la guardia
 * calcola dalla vecchia: ogni forma, nell'ordine, sostituita con «[anonimizzato]» (senza distinguere maiuscole e
 * minuscole, con qualunque spazio tra le parole), poi tagliata a 255 caratteri. Gli anni chiusi restano rifiutati dal
 * controllo iniziale. Il resto della funzione è identico a quello della migrazione precedente
 * (2027_02_02_000100_transaction_descriptions_anonymized).
 */
return new class extends Migration
{
    private const ANONYMIZING = <<<'SQL'

                -- Persona eliminata (app.anonymizing = il suo id, nella stessa transazione): cambia solo la descrizione di un
                -- suo movimento senza ricevuta emessa. Anche annullato.
                IF TG_OP = 'UPDATE' AND current_setting('app.anonymizing', true) IN (NEW.person_id::text, NEW.payer_person_id::text)
                   AND NEW.receipt_id IS NULL
                   AND (to_jsonb(NEW) - 'description') = (to_jsonb(OLD) - 'description') THEN
                    RETURN NEW;
                END IF;
    SQL;

    /**
     * Il calcolo del valore atteso è la stessa espressione di LedgerService::OTHERS_SQL (che aggiorna con una forma alla
     * volta): se cambia una, cambia l'altra. Calcolato dallo stesso motore, il risultato è identico byte per byte.
     */
    private const OTHERS = <<<'SQL'

                -- Persona eliminata, nome nei movimenti di altre persone (app.anonymizing = il suo id, app.anonymizing_name =
                -- le forme del nome in un array JSON di stringhe): cambia solo la descrizione, ed esattamente nel valore atteso.
                IF TG_OP = 'UPDATE' AND NEW.receipt_id IS NULL
                   AND coalesce(current_setting('app.anonymizing', true), '') <> ''
                   AND coalesce(current_setting('app.anonymizing_name', true), '') IS JSON ARRAY
                   AND (to_jsonb(NEW) - 'description') = (to_jsonb(OLD) - 'description') THEN
                    DECLARE
                        names jsonb := current_setting('app.anonymizing_name', true)::jsonb;
                        form jsonb;
                        expected text := OLD.description;
                        direct text;
                        reversed text;
                    BEGIN
                        -- Le due forme del nome della persona (app.anonymizing), lette dalla sua scheda, con gli spazi
                        -- ridotti a uno: il nome c'è ancora, perché l'eliminazione cambia le descrizioni prima della scheda.
                        SELECT lower(regexp_replace(regexp_replace(p.first_name || ' ' || p.last_name, '^\s+|\s+$', '', 'g'), '\s+', ' ', 'g')),
                               lower(regexp_replace(regexp_replace(p.last_name || ' ' || p.first_name, '^\s+|\s+$', '', 'g'), '\s+', ' ', 'g'))
                          INTO direct, reversed
                          FROM app.people p
                         WHERE p.org_id = NEW.org_id
                           AND p.id = CASE WHEN current_setting('app.anonymizing', true) ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
                                           THEN current_setting('app.anonymizing', true)::uuid END;
                        IF NOT FOUND OR jsonb_array_length(names) = 0 THEN
                            expected := NULL;
                        END IF;
                        FOR form IN SELECT x.e FROM jsonb_array_elements(names) WITH ORDINALITY AS x(e, n) ORDER BY x.n LOOP
                            EXIT WHEN expected IS NULL;
                            -- Parole separate da un solo spazio, almeno 5 caratteri (un nome più corto: solo i suoi movimenti),
                            -- uguale (senza distinguere maiuscole e minuscole) a «Nome Cognome» o «Cognome Nome» della persona.
                            IF jsonb_typeof(form) <> 'string' OR (form #>> '{}') !~ '^\S+( \S+)*$' OR char_length(form #>> '{}') < 5
                               OR lower(form #>> '{}') NOT IN (direct, reversed) THEN
                                expected := NULL;
                                EXIT;
                            END IF;
                            -- I caratteri speciali delle espressioni regolari valgono alla lettera; lo spazio diventa \s+.
                            expected := regexp_replace(expected,
                                regexp_replace(regexp_replace(form #>> '{}', '([.^$*+?(){}|\[\]\\])', '\\\1', 'g'), ' ', '\\s+', 'g'),
                                '[anonimizzato]', 'gi');
                        END LOOP;
                        IF expected IS NOT NULL AND NEW.description = left(expected, 255) THEN
                            RETURN NEW;
                        END IF;
                    END;
                END IF;
    SQL;

    public function up(): void
    {
        DB::unprepared(self::guard(self::ANONYMIZING.self::OTHERS));
    }

    public function down(): void
    {
        DB::unprepared(self::guard(self::ANONYMIZING));
    }

    /**
     * @param  literal-string  $anonymizing
     * @return literal-string
     */
    private static function guard(string $anonymizing): string
    {
        return <<<'SQL'
            CREATE OR REPLACE FUNCTION app.transaction_guard() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                fy app.fiscal_years%ROWTYPE;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    -- Solo la cancellazione definitiva dell'associazione: transazione che ha impostato app.purging E
                    -- connessione del proprietario (session_user = current_user, che qui è il proprietario della funzione).
                    -- L'utente dell'applicazione non ha comunque il permesso DELETE su questa tabella.
                    IF current_setting('app.purging', true) = OLD.org_id::text AND session_user = current_user THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'I movimenti della prima nota non si eliminano: si annullano.';
                END IF;

                SELECT * INTO fy FROM app.fiscal_years WHERE org_id = NEW.org_id AND year = NEW.fiscal_year;
                IF NOT FOUND OR NEW.tx_date < fy.starts_on OR NEW.tx_date > fy.ends_on THEN
                    RAISE EXCEPTION 'La data del movimento non appartiene all''anno fiscale indicato.';
                END IF;
                IF fy.status <> 'open' THEN
                    RAISE EXCEPTION 'L''anno fiscale % è chiuso: per modificarlo va riaperto dal Rendiconto (si può riaprire solo l''ultimo anno chiuso).', fy.year;
                END IF;

                -- Cambio del mese di inizio dell'anno fiscale (app.realign_fiscal_years): cambia solo l'anno fiscale.
                IF TG_OP = 'UPDATE' AND current_setting('app.realigning', true) = NEW.org_id::text
                   AND (to_jsonb(NEW) - 'fiscal_year') = (to_jsonb(OLD) - 'fiscal_year') THEN
                    RETURN NEW;
                END IF;
        SQL.$anonymizing.<<<'SQL'

                IF TG_OP = 'INSERT' THEN
                    IF NEW.voided_at IS NOT NULL THEN
                        RAISE EXCEPTION 'Un movimento nuovo non può essere già annullato.';
                    END IF;
                    -- Un anno che precede uno già chiuso non riceve movimenti nuovi, salvo che ne avesse già.
                    IF EXISTS (SELECT 1 FROM app.fiscal_years c WHERE c.org_id = NEW.org_id AND c.status <> 'open' AND c.starts_on > fy.ends_on)
                       AND NOT EXISTS (SELECT 1 FROM app.transactions t WHERE t.org_id = NEW.org_id AND t.fiscal_year = fy.year) THEN
                        RAISE EXCEPTION 'L''anno fiscale % precede un anno già chiuso: non si registrano movimenti in un anno precedente a uno chiuso (per correggere l''anno chiuso va riaperto dal Rendiconto).', fy.year;
                    END IF;
                    IF EXISTS (SELECT 1 FROM app.accounts WHERE org_id = NEW.org_id AND id = NEW.account_id AND closed_at IS NOT NULL) THEN
                        RAISE EXCEPTION 'Il conto è chiuso: riaprilo per registrare movimenti.';
                    END IF;
                    RETURN NEW;
                END IF;

                -- UPDATE: la ricevuta emessa dopo (una volta sola, su un incasso non annullato), il centro di costo di un movimento non annullato, oppure l'annullamento, una volta sola. Nient'altro.
                IF OLD.voided_at IS NULL AND NEW.voided_at IS NULL AND OLD.receipt_id IS NULL AND NEW.receipt_id IS NOT NULL
                   AND (to_jsonb(NEW) - 'receipt_id') = (to_jsonb(OLD) - 'receipt_id') THEN
                    IF NEW.type <> 'income' THEN
                        RAISE EXCEPTION 'La ricevuta si emette solo per un incasso.';
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.voided_at IS NULL AND NEW.voided_at IS NULL
                   AND (to_jsonb(NEW) - 'activity_id') = (to_jsonb(OLD) - 'activity_id') THEN
                    IF NEW.type NOT IN ('income', 'expense') THEN
                        RAISE EXCEPTION 'Un giroconto non si assegna a un''attività.';
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.voided_at IS NOT NULL OR NEW.voided_at IS NULL
                   OR (to_jsonb(NEW) - 'voided_at' - 'void_reason' - 'voided_by') <> (to_jsonb(OLD) - 'voided_at' - 'void_reason' - 'voided_by') THEN
                    RAISE EXCEPTION 'I movimenti della prima nota non si modificano: si annullano.';
                END IF;
                RETURN NEW;
            END
            $$;
        SQL;
    }
};
