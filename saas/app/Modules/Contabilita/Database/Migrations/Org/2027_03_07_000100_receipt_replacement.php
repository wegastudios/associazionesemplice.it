<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ricevuta sostitutiva (come il plugin; decisione di Audit del 14/12/2026, regola di Luca del 3/12 «quel che è deciso per il
 * plugin vale anche qui»).
 *
 * - Annullare una riga di un incasso annulla quella riga sola (e le gambe di un giroconto), non più tutte le righe della
 *   stessa ricevuta. La ricevuta già emessa risulta annullata, con data e motivo, e il suo numero non torna libero.
 * - Per le righe rimaste si può emettere la ricevuta sostitutiva: numero nuovo, data di oggi, legata a quella annullata
 *   (app.receipts.replaces_id, una sola per ricevuta). Le righe rimaste passano alla sostitutiva: è l'unico cambio di
 *   ricevuta che il database accetta, e solo in un anno fiscale aperto.
 *
 * Nessun dato già registrato cambia: una colonna nuova vuota e le due funzioni.
 */
return new class extends Migration
{
    private const ANCHOR = '-- UPDATE: la ricevuta emessa dopo';

    private const BRANCH = <<<'SQL'
                -- Ricevuta sostitutiva: le righe rimaste di una ricevuta annullata passano alla sua sostitutiva, e nient'altro.
                IF OLD.voided_at IS NULL AND NEW.voided_at IS NULL AND OLD.receipt_id IS NOT NULL AND NEW.receipt_id IS NOT NULL
                   AND OLD.receipt_id <> NEW.receipt_id AND (to_jsonb(NEW) - 'receipt_id') = (to_jsonb(OLD) - 'receipt_id') THEN
                    IF NOT EXISTS (SELECT 1 FROM app.receipts r WHERE r.org_id = NEW.org_id AND r.id = OLD.receipt_id AND r.voided_at IS NOT NULL)
                       OR NOT EXISTS (SELECT 1 FROM app.receipts r WHERE r.org_id = NEW.org_id AND r.id = NEW.receipt_id AND r.replaces_id = OLD.receipt_id) THEN
                        RAISE EXCEPTION 'La ricevuta di un incasso cambia solo con la sostitutiva di una ricevuta annullata.';
                    END IF;
                    RETURN NEW;
                END IF;

        SQL;

    public function up(): void
    {
        DB::statement('ALTER TABLE app.receipts ADD COLUMN replaces_id uuid');
        DB::statement('ALTER TABLE app.receipts ADD CONSTRAINT receipts_replaces_fk FOREIGN KEY (org_id, replaces_id) REFERENCES app.receipts(org_id, id)');
        DB::statement('CREATE UNIQUE INDEX receipts_replaces ON app.receipts (org_id, replaces_id) WHERE replaces_id IS NOT NULL');

        $guard = self::guard();
        if (! str_contains($guard, self::ANCHOR)) {
            throw new RuntimeException('transaction_guard: punto di inserimento non trovato.');
        }
        self::exec(str_replace(self::ANCHOR, self::BRANCH.self::ANCHOR, $guard));
        DB::unprepared(self::void(false));
    }

    public function down(): void
    {
        DB::unprepared(self::void(true));
        self::exec(str_replace(self::BRANCH, '', self::guard()));
        DB::statement('DROP INDEX app.receipts_replaces');
        DB::statement('ALTER TABLE app.receipts DROP CONSTRAINT receipts_replaces_fk');
        DB::statement('ALTER TABLE app.receipts DROP COLUMN replaces_id');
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

    /**
     * Annullamento: la riga sola (o le gambe del giroconto); la ricevuta emessa risulta annullata. Con $group come prima.
     *
     * @return literal-string
     */
    private static function void(bool $group): string
    {
        $receiptRows = $group ? "\n                    OR (tx.receipt_id IS NOT NULL AND receipt_id = tx.receipt_id)" : '';
        $onlyOpen = $group ? '' : ' AND voided_at IS NULL';

        return <<<SQL
            CREATE OR REPLACE FUNCTION app.void_transaction(p_id uuid, p_reason text, p_by uuid) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS \$\$
            DECLARE
                org uuid := NULLIF(current_setting('app.org_id', true), '')::uuid;
                tx app.transactions%ROWTYPE;
                reason text := left(coalesce(NULLIF(btrim(p_reason), ''), 'Annullato'), 255);
                n integer;
            BEGIN
                SELECT * INTO tx FROM app.transactions WHERE org_id = org AND id = p_id FOR UPDATE;
                IF NOT FOUND OR tx.voided_at IS NOT NULL THEN
                    RAISE EXCEPTION 'Movimento non trovato o già annullato.';
                END IF;

                UPDATE app.transactions SET voided_at = now(), void_reason = reason, voided_by = p_by
                WHERE org_id = org AND voided_at IS NULL AND (
                    id = p_id
                    OR (tx.transfer_id IS NOT NULL AND transfer_id = tx.transfer_id){$receiptRows}
                );
                GET DIAGNOSTICS n = ROW_COUNT;

                IF tx.receipt_id IS NOT NULL THEN
                    UPDATE app.receipts SET voided_at = now(), void_reason = reason WHERE org_id = org AND id = tx.receipt_id{$onlyOpen};
                END IF;

                RETURN n;
            END
            \$\$;
            SQL;
    }
};
