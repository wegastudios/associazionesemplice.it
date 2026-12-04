<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * Rimborsi spese ai volontari per competenza nella partita doppia (Contabilità avanzata; titolare 4/12/2026, risposta 1 «si»
 * e QA-3: nell'avanzata la competenza è fissa; la vista per cassa sta in Fiscalità).
 * - Approvato, il rimborso è un costo dell'anno fiscale della spesa: se a fine anno non è ancora pagato, una scrittura
 *   all'ultimo giorno porta il costo contro «Altri debiti» (debito verso il volontario).
 * - Il pagamento dell'anno dopo chiude il debito invece di contare di nuovo il costo.
 * - Conta solo se l'approvazione è arrivata con l'anno della spesa ancora aperto (o prima della sua chiusura): un anno chiuso
 *   non cambia, e il pagamento resta un costo dell'anno in cui si paga.
 * Il rendiconto per cassa (Mod. D) e la prima nota non cambiano. Spenta con SAAS_REFUND_ACCRUAL. DA FAR CONTROLLARE AI CONSULENTI.
 */
final readonly class RefundAccruals
{
    public function __construct(
        private AddOns $features,
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::RefundAccrual);
    }

    /**
     * I rimborsi della spesa dell'anno ancora da pagare alla fine dell'anno.
     *
     * @param  array{year: int, starts_on: string, ends_on: string}  $fy
     * @return list<array{number: int, cents: int}>
     */
    public function unpaidAt(array $fy): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $closedAt = $this->closedOn($fy['year']);
        $out = [];
        foreach ($this->connection()->table('app.volunteer_refunds')->whereIn('status', [RefundRules::APPROVED, RefundRules::PAID])
            ->whereBetween('expense_date', [$fy['starts_on'], $fy['ends_on']])->whereNotNull('decided_on')
            ->where(static fn (Builder $q): Builder => $q->where('status', RefundRules::APPROVED)->orWhere('paid_on', '>', $fy['ends_on']))
            ->orderBy('number')->get(['number', 'amount_cents', 'decided_on']) as $r) {
            $decided = is_string($r->decided_on ?? null) ? substr($r->decided_on, 0, 10) : '';
            if ($closedAt !== null && $decided > $closedAt) {
                continue;
            }
            $out[] = ['number' => is_numeric($r->number ?? null) ? (int) $r->number : 0, 'cents' => is_numeric($r->amount_cents ?? null) ? (int) $r->amount_cents : 0];
        }

        return $out;
    }

    /**
     * I pagamenti dell'anno che chiudono un debito di un anno prima: movimento => anno della spesa.
     *
     * @param  array{year: int, starts_on: string, ends_on: string}  $fy
     * @return array<string, int>
     */
    public function settledIn(array $fy): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $years = [];
        foreach ($this->connection()->table('app.fiscal_years')->get(['year', 'starts_on', 'ends_on', 'closed_at']) as $y) {
            $years[] = ['year' => is_numeric($y->year ?? null) ? (int) $y->year : 0, 'from' => substr(is_string($y->starts_on ?? null) ? $y->starts_on : '', 0, 10),
                'to' => substr(is_string($y->ends_on ?? null) ? $y->ends_on : '', 0, 10), 'closed' => is_string($y->closed_at ?? null) ? substr($y->closed_at, 0, 10) : null];
        }
        $out = [];
        foreach ($this->connection()->table('app.volunteer_refunds')->where('status', RefundRules::PAID)->whereNotNull('tx_id')->whereNotNull('decided_on')
            ->whereBetween('paid_on', [$fy['starts_on'], $fy['ends_on']])->where('expense_date', '<', $fy['starts_on'])
            ->get(['tx_id', 'expense_date', 'decided_on']) as $r) {
            $expense = is_string($r->expense_date ?? null) ? substr($r->expense_date, 0, 10) : '';
            $decided = is_string($r->decided_on ?? null) ? substr($r->decided_on, 0, 10) : '';
            foreach ($years as $y) {
                if ($expense >= $y['from'] && $expense <= $y['to'] && ($y['closed'] === null || $decided <= $y['closed']) && is_string($r->tx_id ?? null)) {
                    $out[$r->tx_id] = $y['year'];
                }
            }
        }

        return $out;
    }

    /** La voce di prima nota dei rimborsi (per il conto di costo della scrittura di fine anno). */
    public function categoryId(): ?string
    {
        $id = $this->connection()->table('app.categories')->where('kind', CategoryKind::MemberReimbursement->value)->orderBy('id')->value('id');

        return is_string($id) ? $id : null;
    }

    private function closedOn(int $year): ?string
    {
        $at = $this->connection()->table('app.fiscal_years')->where('year', $year)->where('status', 'closed')->value('closed_at');

        return is_string($at) ? substr($at, 0, 10) : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
