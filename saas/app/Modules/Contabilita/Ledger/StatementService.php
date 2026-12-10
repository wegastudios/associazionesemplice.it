<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Fiscal\AccountingViews;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/**
 * Rendiconto per cassa di un esercizio: entrate e uscite per raggruppamento e categoria, saldi dei conti a inizio e a
 * fine esercizio. I movimenti annullati non contano, i giroconti nemmeno (spostano denaro tra conti, non sono entrate né
 * uscite). Gli storni dell'entrata (restituzioni di incassi) si sottraggono dalla loro voce d'entrata e non sono uscite:
 * il risultato dell'anno non cambia.
 *
 * @phpstan-type Statement array{
 *     year: int, starts_on: string, ends_on: string, status: string,
 *     income: list<array{group: string, category: string, cents: int}>,
 *     expense: list<array{group: string, category: string, cents: int}>,
 *     totals: array{income: int, expense: int, result: int},
 *     funds?: array{accrued: int, released: int, excess?: int, bound?: int},
 *     net_of_reversals?: bool,
 *     accounts: list<array{name: string, opening: int, closing: int}>
 * }
 */
final readonly class StatementService
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    /**
     * @param  bool|null  $cash  true = per cassa pura (fac simile del Mod. D), false = per competenza dei fondi; null = la
     *                           scelta dell'ente (gestione per cassa pura, Fiscalità), di partenza per competenza
     * @return Statement
     */
    public function forYear(int $year, ?bool $cash = null): array
    {
        $cash ??= app(AccountingViews::class)->cashOnly();
        $c = $this->db->connection($this->context->require()->connection);
        $fy = $c->table('app.fiscal_years')->where('year', $year)->first(['starts_on', 'ends_on', 'status']);
        if ($fy === null || ! is_string($fy->starts_on) || ! is_string($fy->ends_on) || ! is_string($fy->status)) {
            throw new LedgerError("L'anno fiscale {$year} non esiste.");
        }

        $rows = $c->select(<<<'SQL'
            SELECT CASE WHEN t.reversal THEN 'income' ELSE t.type END AS side, coalesce(c.fiscal_group, 'Altro') AS grp, c.name AS category,
                   sum(CASE WHEN t.reversal THEN -t.amount_cents ELSE t.amount_cents END) AS cents
            FROM app.transactions t JOIN app.categories c ON c.org_id = t.org_id AND c.id = t.category_id
            WHERE t.fiscal_year = ? AND t.voided_at IS NULL AND t.type IN ('income', 'expense')
              -- Il rimborso pagato da un fondo non si conta: la quota è già un'uscita nell'anno in cui si è accantonata.
              -- Per cassa pura sì: il rimborso è un'uscita quando si paga.
              AND (?::boolean OR NOT EXISTS (SELECT 1 FROM app.fund_entries fe WHERE fe.org_id = t.org_id AND fe.tx_id = t.id AND fe.kind = 'payout'))
            GROUP BY side, grp, c.name
            ORDER BY grp, c.name
        SQL, [$year, $cash ? 'true' : 'false']);

        $income = [];
        $expense = [];
        foreach ($rows as $r) {
            if (! is_object($r)) {
                continue;
            }
            $line = [
                'group' => is_string($r->grp ?? null) ? $r->grp : '',
                'category' => is_string($r->category ?? null) ? $r->category : '',
                'cents' => is_numeric($r->cents ?? null) ? (int) $r->cents : 0,
            ];
            if (($r->side ?? null) === 'income') {
                $income[] = $line;
            } else {
                $expense[] = $line;
            }
        }
        // Per cassa pura (Fiscalità, 4/12/2026): i rimborsi si contano quando si pagano, i fondi non entrano nel rendiconto.
        $funds = $cash ? ['accrued' => 0, 'released' => 0, 'excess' => 0] : app(FundYearClose::class)->inPeriod($fy->starts_on, $fy->ends_on);
        // Accantonamenti per i rimborsi ai volontari (fondi, passo E4): uscita dell'anno in cui si accantona, meno il liberato.
        if ($funds['accrued'] !== 0 || $funds['released'] !== 0) {
            $expense[] = ['group' => 'Accantonamenti', 'category' => 'Accantonamenti per rimborsi (fondi)', 'cents' => $funds['accrued'] - $funds['released']];
        }
        // Regola dei fondi del plugin (2B): la parte di un rimborso pagata oltre l'accantonato è un costo dell'anno di
        // competenza (P3, 4/12/2026); quella di un anno chiuso è una rettifica, su una riga per anno (Q-B).
        $adjustments = $cash ? [] : app(FundService::class)->payoutExcessAdjustmentsIn($fy->starts_on, $fy->ends_on);
        $current = $funds['excess'] - array_sum($adjustments);
        if ($current > 0) {
            $expense[] = ['group' => 'Accantonamenti', 'category' => 'Rimborsi pagati oltre l\'accantonato (fondi)', 'cents' => $current];
        }
        foreach ($adjustments as $competence => $cents) {
            $expense[] = ['group' => 'Accantonamenti', 'category' => 'Rettifica di competenza dell\'anno '.$competence.': rimborsi oltre l\'accantonato (fondi)', 'cents' => $cents];
        }
        $totalIncome = array_sum(array_column($income, 'cents'));
        $totalExpense = array_sum(array_column($expense, 'cents'));

        // Saldi a ritroso dal saldo di oggi (app.account_balances: saldo iniziale più tutti i movimenti non stornati,
        // tenuto dai trigger): si tolgono i movimenti da inizio anno in poi, senza rileggere quelli degli anni prima.
        // Stesso risultato della somma di tutti i movimenti precedenti. I movimenti si sommano per conto prima di unire i
        // saldi: la riga del saldo cambia a ogni movimento e non va riletta per ogni movimento.
        $accounts = $c->select(<<<'SQL'
            SELECT a.name, b.balance_cents - coalesce(m.since_start, 0) AS opening, b.balance_cents - coalesce(m.after_end, 0) AS closing
            FROM app.accounts a
            JOIN app.account_balances b ON b.org_id = a.org_id AND b.account_id = a.id
            LEFT JOIN (
                SELECT account_id,
                       sum(CASE WHEN type IN ('income', 'transfer_in') THEN amount_cents ELSE -amount_cents END) AS since_start,
                       sum(CASE WHEN type IN ('income', 'transfer_in') THEN amount_cents ELSE -amount_cents END) FILTER (WHERE tx_date > ?) AS after_end
                FROM app.transactions
                WHERE voided_at IS NULL AND tx_date >= ?
                GROUP BY account_id
            ) m ON m.account_id = a.id
            ORDER BY a.sort_order, a.name
        SQL, [$fy->ends_on, $fy->starts_on]);

        return [
            'year' => $year,
            'starts_on' => $fy->starts_on,
            'ends_on' => $fy->ends_on,
            'status' => $fy->status,
            'income' => $income,
            'expense' => $expense,
            'totals' => ['income' => $totalIncome, 'expense' => $totalExpense, 'result' => $totalIncome - $totalExpense],
            // Regola dei fondi (QA-4, 4/12/2026): di cui vincolato nei fondi a fine anno, sotto i conti.
            'funds' => $funds + (app(FundService::class)->rule() ? ['bound' => app(FundService::class)->boundAt($fy->ends_on)] : []),
            // Dall'1/12/2026 le entrate sono al netto degli storni; le fotografie più vecchie non hanno questa chiave.
            'net_of_reversals' => true,
            'accounts' => array_values(array_map(static fn (object $a): array => [
                'name' => is_string($a->name ?? null) ? $a->name : '',
                'opening' => is_numeric($a->opening ?? null) ? (int) $a->opening : 0,
                'closing' => is_numeric($a->closing ?? null) ? (int) $a->closing : 0,
            ], array_filter($accounts, is_object(...)))),
        ];
    }
}
