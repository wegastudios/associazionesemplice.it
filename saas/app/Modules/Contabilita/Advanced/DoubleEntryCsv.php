<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Documenti\Contracts\Csv;

/**
 * I CSV della partita doppia: libro giornale, bilancio di verifica, mastrino. Una riga per riga di scrittura.
 *
 * @phpstan-import-type Entry from DoubleEntry
 * @phpstan-import-type Total from DoubleEntry
 */
final class DoubleEntryCsv
{
    /**
     * @param  list<Entry>  $journal
     * @param  array<string, string>  $names
     */
    public static function journal(array $journal, array $names): string
    {
        $rows = [];
        $n = 0;
        foreach ($journal as $e) {
            $n++;
            foreach ($e['lines'] as $l) {
                $rows[] = [$n, date('d/m/Y', (int) strtotime($e['date'])), $e['ref'], $e['description'], $l['code'], $names[$l['code']] ?? $l['code'], $l['detail'],
                    $l['debit'] === 0 ? '' : Money::plain($l['debit']), $l['credit'] === 0 ? '' : Money::plain($l['credit'])];
            }
        }

        return Csv::build(['Scrittura', 'Data', 'Documento', 'Descrizione', 'Codice', 'Conto', 'Dettaglio', 'Dare', 'Avere'], $rows);
    }

    /** @param array{rows: list<Total>, debit: int, credit: int, balanced: bool, result: int} $trial */
    public static function trialBalance(array $trial): string
    {
        $rows = [];
        foreach ($trial['rows'] as $r) {
            $rows[] = [$r['code'], $r['name'], ChartRules::NATURE_LABELS[$r['nature']] ?? '', Money::plain($r['debit']), Money::plain($r['credit']), Money::plain($r['balance'])];
        }
        $rows[] = ['', 'Totale', '', Money::plain($trial['debit']), Money::plain($trial['credit']), ''];

        return Csv::build(['Codice', 'Conto', 'Natura', 'Dare', 'Avere', 'Saldo'], $rows);
    }

    /** @param list<array{date: string, ref: string, description: string, detail: string, debit: int, credit: int, balance: int}> $ledger */
    public static function ledger(array $ledger): string
    {
        $rows = [];
        foreach ($ledger as $l) {
            $rows[] = [date('d/m/Y', (int) strtotime($l['date'])), $l['ref'], $l['description'], $l['detail'],
                $l['debit'] === 0 ? '' : Money::plain($l['debit']), $l['credit'] === 0 ? '' : Money::plain($l['credit']), Money::plain($l['balance'])];
        }

        return Csv::build(['Data', 'Documento', 'Descrizione', 'Dettaglio', 'Dare', 'Avere', 'Saldo'], $rows);
    }
}
