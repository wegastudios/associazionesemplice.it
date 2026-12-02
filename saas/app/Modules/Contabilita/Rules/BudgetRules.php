<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use App\Modules\Contabilita\Contracts\CategoryKind;

/**
 * Regole pure del bilancio preventivo (dal plugin, BudgetRules): confronto di una voce con il consuntivo, totali, copia
 * dall'anno prima. Nel gestionale il preventivo segue l'anno fiscale. Il resto sta in {@see \App\Modules\Contabilita\Budget\BudgetService}.
 *
 * @phpstan-type Line array{category_id: string, type: string, planned: int}
 * @phpstan-type Row array{category_id: string, type: string, planned: int, actual: int, diff: int, percent: int|null, status: string}
 * @phpstan-type Totals array{income_planned: int, income_actual: int, expense_planned: int, expense_actual: int, result_planned: int, result_actual: int}
 */
final class BudgetRules
{
    public const INCOME = 'income';

    public const EXPENSE = 'expense';

    public const OK = 'ok';

    public const NEAR = 'near';

    public const OVER = 'over';

    public const UNPLANNED = 'unplanned';

    public const NONE = 'none';

    /** Oltre questa quota del preventivo una spesa risulta «quasi esaurita». */
    public const NEAR_PERCENT = 90;

    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    /** Massimo per una voce: 100 milioni di euro, come per i movimenti. */
    public const MAX_CENTS = 10_000_000_000;

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return [self::DRAFT => 'In preparazione', self::APPROVED => 'Approvato'];
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [self::OK => 'nei limiti', self::NEAR => 'quasi esaurita', self::OVER => 'oltre il preventivo', self::UNPLANNED => 'non prevista', self::NONE => '—'];
    }

    /** Anno valido per un preventivo (2000–2100). */
    public static function validYear(int $year): bool
    {
        return $year >= 2000 && $year <= 2100;
    }

    /**
     * Una voce messa a confronto con il consuntivo. La differenza è «a favore» se positiva: per le entrate è quanto si è
     * incassato in più, per le uscite quanto resta da spendere.
     *
     * @return array{diff: int, percent: int|null, status: string}
     */
    public static function compare(string $type, int $planned, int $actual): array
    {
        $diff = $type === self::INCOME ? $actual - $planned : $planned - $actual;
        if ($planned <= 0) {
            return ['diff' => $diff, 'percent' => null, 'status' => $actual > 0 ? self::UNPLANNED : self::NONE];
        }
        $percent = (int) round($actual * 100 / $planned);
        $status = self::OK;
        if ($type === self::EXPENSE) {
            if ($actual > $planned) {
                $status = self::OVER;
            } elseif ($percent >= self::NEAR_PERCENT) {
                $status = self::NEAR;
            }
        }

        return ['diff' => $diff, 'percent' => $percent, 'status' => $status];
    }

    /**
     * Unisce le voci del preventivo con il consuntivo per categoria: ogni categoria con spese o entrate reali compare anche
     * se non prevista.
     *
     * @param  list<Line>  $lines
     * @param  array<string, int>  $actual  category_id => centesimi
     * @param  array<string, string>  $types  category_id => income|expense (per le voci non previste)
     * @return list<Row>
     */
    public static function merge(array $lines, array $actual, array $types): array
    {
        $rows = [];
        foreach ($lines as $l) {
            $rows[$l['category_id']] = ['category_id' => $l['category_id'], 'type' => $l['type'], 'planned' => $l['planned'], 'actual' => $actual[$l['category_id']] ?? 0];
        }
        foreach ($actual as $cid => $cents) {
            $cid = (string) $cid;
            if (! isset($rows[$cid]) && $cents > 0 && isset($types[$cid])) {
                $rows[$cid] = ['category_id' => $cid, 'type' => $types[$cid], 'planned' => 0, 'actual' => $cents];
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = $r + self::compare($r['type'], $r['planned'], $r['actual']);
        }

        return $out;
    }

    /**
     * @param  list<array{type: string, planned: int, actual: int}>  $rows
     * @return Totals
     */
    public static function totals(array $rows): array
    {
        $t = ['income_planned' => 0, 'income_actual' => 0, 'expense_planned' => 0, 'expense_actual' => 0];
        foreach ($rows as $r) {
            if ($r['type'] === self::INCOME) {
                $t['income_planned'] += $r['planned'];
                $t['income_actual'] += $r['actual'];
            } else {
                $t['expense_planned'] += $r['planned'];
                $t['expense_actual'] += $r['actual'];
            }
        }

        return $t + [
            'result_planned' => $t['income_planned'] - $t['expense_planned'],
            'result_actual' => $t['income_actual'] - $t['expense_actual'],
        ];
    }

    /** Un importo cambiato di una percentuale (da −100 a +1000), arrotondato al centesimo e mai sotto zero. */
    public static function scale(int $cents, int $percent): int
    {
        return max(0, (int) round($cents * (100 + max(-100, min(1000, $percent))) / 100));
    }

    /** Entrata o uscita per la natura della categoria; null per le rettifiche di cassa e le nature sconosciute. */
    public static function typeOfKind(string $kind): ?string
    {
        $k = CategoryKind::tryFrom($kind);
        if ($k === null || $k === CategoryKind::Adjustment) {
            return null;
        }

        return $k->isIncome() ? self::INCOME : ($k->isExpense() ? self::EXPENSE : null);
    }
}
