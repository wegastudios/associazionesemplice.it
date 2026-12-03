<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Metrics;

use App\Modules\Ai\Contracts\MetricQuery;
use App\Modules\Ai\Contracts\MetricTable;
use App\Modules\Contabilita\Budget\BudgetService;
use App\Modules\Contabilita\Budget\ManagementReport;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\ProvisionalStatement;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Contabilita\Ledger\StatementSnapshots;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/**
 * I calcoli delle metriche della contabilità (domande sui dati): solo totali, con le regole del rendiconto per cassa
 * (movimenti non stornati, niente giroconti, storni tolti dagli incassi). Gli anni chiusi si leggono dalla fotografia.
 *
 * @phpstan-import-type Statement from StatementService
 */
final readonly class AccountingMetrics
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private StatementSnapshots $statements,
        private ProvisionalStatement $provisional,
        private ManagementReport $report,
        private BudgetService $budgets,
    ) {}

    /** Entrate, uscite e risultato per anno fiscale. */
    public function totalsByYear(MetricQuery $q): MetricTable
    {
        $rows = [];
        foreach ($q->years as $year) {
            $s = $this->statement($year);
            if ($s !== null) {
                $rows[] = ['label' => self::yearLabel($year, $q), 'values' => [$s['totals']['income'], $s['totals']['expense'], $s['totals']['result']]];
            }
        }

        return new MetricTable('Anno fiscale', ['Entrate', 'Uscite', 'Risultato'], $rows, MetricTable::CENTS, series: true, note: 'Rendiconto per cassa; gli anni chiusi dalla loro fotografia.');
    }

    /** Entrate e uscite mese per mese in un anno fiscale (fino a oggi). */
    public function monthly(MetricQuery $q): MetricTable
    {
        $p = $q->fiscalPeriod($q->year);
        $today = now()->toDateString();
        $rows = [];
        for ($m = $p['from']; $m <= $p['to'] && $m <= $today; $m = date('Y-m-d', (int) strtotime($m.' +1 month'))) {
            $t = $this->provisional->totals($m, date('Y-m-t', (int) strtotime($m)));
            $rows[] = ['label' => date('m/Y', (int) strtotime($m)), 'values' => [$t['income'], $t['expense']]];
        }

        return new MetricTable('Mese', ['Entrate', 'Uscite'], $rows, MetricTable::CENTS, series: true, note: 'Anno fiscale '.self::yearLabel($q->year, $q).', per data del movimento.');
    }

    /** Entrate o uscite di un anno per categoria. */
    public function byCategory(MetricQuery $q): MetricTable
    {
        $side = $q->kind === 'expense' ? 'expense' : 'income';
        $s = $this->statement($q->year);
        $sums = [];
        foreach ($s[$side] ?? [] as $line) {
            $sums[$line['category']] = ($sums[$line['category']] ?? 0) + $line['cents'];
        }
        arsort($sums);
        $rows = [];
        foreach ($sums as $name => $cents) {
            $rows[] = ['label' => (string) $name, 'values' => [$cents]];
        }

        return new MetricTable('Categoria', [$side === 'income' ? 'Entrate' : 'Uscite'], $rows, MetricTable::CENTS, note: 'Anno fiscale '.self::yearLabel($q->year, $q).'.');
    }

    /** Il rendiconto di un anno per sezione (Mod. D). */
    public function sections(MetricQuery $q): MetricTable
    {
        $s = $this->statement($q->year);
        $rows = [];
        foreach (['income' => 'Entrate', 'expense' => 'Uscite'] as $side => $name) {
            $sums = [];
            foreach ($s[$side] ?? [] as $line) {
                $sums[$line['group']] = ($sums[$line['group']] ?? 0) + $line['cents'];
            }
            foreach ($sums as $group => $cents) {
                $rows[] = ['label' => $name.' · '.$group, 'values' => [$cents]];
            }
        }
        if ($s !== null) {
            $rows[] = ['label' => 'Risultato (avanzo o disavanzo)', 'values' => [$s['totals']['result']]];
        }

        return new MetricTable('Sezione', ['Importo'], $rows, MetricTable::CENTS, note: 'Rendiconto per cassa, anno fiscale '.self::yearLabel($q->year, $q).'.');
    }

    /** Saldo dei conti oggi. */
    public function balances(): MetricTable
    {
        $l = $this->report->liquidity();
        $rows = [];
        foreach ($l['accounts'] as $a) {
            $rows[] = ['label' => $a['name'].($a['closed'] ? ' (chiuso)' : ''), 'values' => [$a['cents']]];
        }
        $rows[] = ['label' => 'Totale', 'values' => [$l['balances']]];

        return new MetricTable('Conto', ['Saldo'], $rows, MetricTable::CENTS, note: 'Saldi di oggi.');
    }

    /** Incassi di un tipo di categoria (quote associative, erogazioni liberali) per anno fiscale. */
    public function kindByYear(MetricQuery $q, string $kind, string $column): MetricTable
    {
        $sums = [];
        if ($q->years !== []) {
            foreach ($this->db->connection($this->context->require()->connection)->select(<<<'SQL'
                SELECT t.fiscal_year AS year, coalesce(sum(CASE WHEN t.reversal THEN -t.amount_cents ELSE t.amount_cents END), 0) AS cents
                FROM app.transactions t
                JOIN app.categories c ON c.org_id = t.org_id AND c.id = t.category_id
                WHERE t.voided_at IS NULL AND c.kind = ? AND (t.type = 'income' OR (t.type = 'expense' AND t.reversal))
                  AND t.fiscal_year BETWEEN ? AND ?
                GROUP BY t.fiscal_year
            SQL, [$kind, min($q->years), max($q->years)]) as $r) {
                if (is_object($r) && is_numeric($r->year ?? null) && is_numeric($r->cents ?? null)) {
                    $sums[(int) $r->year] = (int) $r->cents;
                }
            }
        }
        $rows = [];
        foreach ($q->years as $year) {
            $rows[] = ['label' => self::yearLabel($year, $q), 'values' => [$sums[$year] ?? 0]];
        }

        return new MetricTable('Anno fiscale', [$column], $rows, MetricTable::CENTS, series: true, note: 'Incassi netti degli storni, per anno fiscale.');
    }

    /** Entrate, uscite e margine per attività (centro di costo) in un anno fiscale. */
    public function activities(MetricQuery $q): MetricTable
    {
        $r = $this->report->year($q->year);
        $rows = [];
        foreach ([...$r['centers'], $r['general']] as $c) {
            $rows[] = ['label' => $c['name'], 'values' => [$c['income'], $c['expense'], $c['margin']]];
        }

        return new MetricTable('Attività', ['Entrate', 'Uscite', 'Margine'], $rows, MetricTable::CENTS, note: 'Anno fiscale '.self::yearLabel($q->year, $q).'; «generali» sono i movimenti senza attività.');
    }

    /** Preventivo e consuntivo di un anno fiscale, voce per voce. */
    public function budget(MetricQuery $q): MetricTable
    {
        $b = $this->budgets->byYear($q->year);
        if ($b === null) {
            return new MetricTable('Voce', ['Preventivo', 'Consuntivo'], [], MetricTable::CENTS, note: 'Nessun preventivo per l\'anno fiscale '.self::yearLabel($q->year, $q).'.');
        }
        $rows = [];
        foreach ($this->budgets->compare($b['id'])['rows'] as $row) {
            $rows[] = ['label' => ($row['type'] === 'income' ? 'Entrate · ' : 'Uscite · ').$row['name'], 'values' => [$row['planned'], $row['actual']]];
        }

        return new MetricTable('Voce', ['Preventivo', 'Consuntivo'], $rows, MetricTable::CENTS, note: 'Anno fiscale '.self::yearLabel($q->year, $q).'.');
    }

    public static function yearLabel(int $year, MetricQuery $q): string
    {
        return $q->startMonth === 1 ? (string) $year : $year.'/'.($year + 1);
    }

    /**
     * Il rendiconto dell'anno, o null se l'anno non c'è.
     *
     * @return Statement|null
     */
    private function statement(int $year): ?array
    {
        try {
            return $this->statements->forYear($year)['statement'];
        } catch (LedgerError) {
            return null;
        }
    }
}
