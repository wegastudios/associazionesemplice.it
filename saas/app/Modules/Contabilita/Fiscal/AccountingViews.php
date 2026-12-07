<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * Cassa e competenza (add-on Fiscalità; titolare 4/12/2026, QA-3 opzione 2: come il Plugin Pro Fiscale).
 * - Doppia vista del rendiconto: per competenza (di partenza: i fondi per competenza) e per cassa pura (fac simile del
 *   Mod. D da far controllare e presentare al commercialista: solo entrate e uscite di cassa, i rimborsi quando si pagano).
 * - Raccordo riga per riga dal risultato per cassa a quello per competenza (righe della proposta comune Plugin e gestionale).
 * - «Gestione per cassa pura», scelta dell'ente: il rendiconto è solo per cassa; i fondi dicono ancora quanto si deve ai
 *   volontari ma non entrano nel rendiconto.
 * Spenta con SAAS_ACCOUNTING_VIEWS. DA FAR CONTROLLARE AI CONSULENTI.
 */
final readonly class AccountingViews
{
    public const CASH_BASIS = 'contabilita.cash_basis';

    public function __construct(
        private AddOns $features,
        private OrgSettings $settings,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::AccountingViews);
    }

    /** L'ente ha scelto la gestione per cassa pura (vale solo con la funzione accesa). */
    public function cashOnly(): bool
    {
        return $this->enabled() && (bool) $this->settings->get(self::CASH_BASIS, false);
    }

    public function setCashOnly(bool $on): void
    {
        $this->settings->set(self::CASH_BASIS, $on);
    }

    /**
     * Raccordo dal risultato per cassa a quello per competenza; le righe a zero non compaiono.
     *
     * @return array{cash: int, lines: list<array{label: string, cents: int}>, accrual: int}
     */
    public function reconciliation(int $year): array
    {
        $statements = app(StatementService::class);
        $cash = $statements->forYear($year, true);
        $accrual = $statements->forYear($year, false);
        $funds = $accrual['funds'] ?? ['accrued' => 0, 'released' => 0, 'excess' => 0];
        $adjustments = app(FundService::class)->payoutExcessAdjustmentsIn($cash['starts_on'], $cash['ends_on']);
        $excess = ($funds['excess'] ?? 0) - array_sum($adjustments);
        $lines = [
            ['label' => 'meno gli accantonamenti per i rimborsi dell\'anno', 'cents' => -$funds['accrued']],
            ['label' => 'più le somme liberate dai fondi', 'cents' => $funds['released']],
            ['label' => 'più i rimborsi pagati nell\'anno a carico dei fondi accantonati', 'cents' => $this->payoutsIn($year)],
            ['label' => 'meno i rimborsi pagati oltre l\'accantonato, di competenza dell\'anno', 'cents' => -$excess],
        ];
        foreach ($adjustments as $y => $cents) {
            $lines[] = ['label' => 'meno le rettifiche di competenza dell\'anno '.$y.' (rimborsi oltre l\'accantonato)', 'cents' => -$cents];
        }

        return [
            'cash' => $cash['totals']['result'],
            'lines' => array_values(array_filter($lines, static fn (array $l): bool => $l['cents'] !== 0)),
            'accrual' => $accrual['totals']['result'],
        ];
    }

    /** I rimborsi pagati dai fondi nell'anno (movimenti non annullati). */
    private function payoutsIn(int $year): int
    {
        $sum = $this->db->connection($this->context->require()->connection)->table('app.transactions as t')->where('t.fiscal_year', $year)->whereNull('t.voided_at')
            ->whereExists(static fn (Builder $q): Builder => $q->from('app.fund_entries as fe')->whereColumn('fe.tx_id', 't.id')->where('fe.kind', 'payout'))
            ->sum('t.amount_cents');

        return is_numeric($sum) ? (int) $sum : 0;
    }
}
