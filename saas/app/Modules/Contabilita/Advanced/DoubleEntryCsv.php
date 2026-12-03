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

    /**
     * Mod. A in CSV: una riga per voce, con i totali di sezione e di attivo e passivo.
     *
     * @param  array{assets: list<array{key: string, label: string, rows: list<array{code: string, name: string, current: int, previous: int|null}>, current: int, previous: int|null}>, liabilities: list<array{key: string, label: string, rows: list<array{code: string, name: string, current: int, previous: int|null}>, current: int, previous: int|null}>, total_assets: int, total_liabilities: int, previous_assets: int|null, previous_liabilities: int|null, has_previous: bool}  $s
     */
    public static function balanceSheet(array $s, int $year): string
    {
        $rows = [];
        foreach (['Attivo' => $s['assets'], 'Passivo' => $s['liabilities']] as $side => $sections) {
            foreach ($sections as $sec) {
                foreach ($sec['rows'] as $r) {
                    $rows[] = [$side, $sec['label'], $r['code'], $r['name'], Money::plain($r['current']), self::opt($r['previous'])];
                }
                $rows[] = [$side, $sec['label'], '', 'Totale', Money::plain($sec['current']), self::opt($sec['previous'])];
            }
        }
        $rows[] = ['Attivo', '', '', 'Totale attivo', Money::plain($s['total_assets']), self::opt($s['previous_assets'])];
        $rows[] = ['Passivo', '', '', 'Totale passivo', Money::plain($s['total_liabilities']), self::opt($s['previous_liabilities'])];

        return Csv::build(['Lato', 'Sezione', 'Codice', 'Voce', (string) $year, (string) ($year - 1)], $rows);
    }

    /**
     * Mod. B in CSV: costi e proventi per area, risultato di ogni area, imposte e risultato.
     *
     * @param  array{areas: list<array{key: string, label: string, costs: list<array{code: string, name: string, current: int, previous: int|null}>, revenues: list<array{code: string, name: string, current: int, previous: int|null}>, costs_total: int, revenues_total: int, result: int, previous_result: int|null}>, before_taxes: int, taxes: int, result: int, previous_result: int|null, has_previous: bool}  $o
     */
    public static function operatingStatement(array $o, int $year): string
    {
        $rows = [];
        foreach ($o['areas'] as $a) {
            foreach (['Costi e oneri' => $a['costs'], 'Proventi e ricavi' => $a['revenues']] as $type => $list) {
                foreach ($list as $r) {
                    $rows[] = [$a['label'], $type, $r['code'], $r['name'], Money::plain($r['current']), self::opt($r['previous'])];
                }
            }
            $rows[] = [$a['label'], '', '', 'Avanzo/disavanzo dell\'area', Money::plain($a['result']), self::opt($a['previous_result'])];
        }
        $rows[] = ['', '', '', 'Avanzo/disavanzo prima delle imposte', Money::plain($o['before_taxes']), ''];
        $rows[] = ['', '', 'RG.I', 'Imposte', Money::plain($o['taxes']), ''];
        $rows[] = ['', '', '', 'Avanzo/disavanzo d\'esercizio', Money::plain($o['result']), self::opt($o['previous_result'])];

        return Csv::build(['Area', 'Tipo', 'Codice', 'Voce', (string) $year, (string) ($year - 1)], $rows);
    }

    private static function opt(?int $cents): string
    {
        return $cents === null ? '' : Money::plain($cents);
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
