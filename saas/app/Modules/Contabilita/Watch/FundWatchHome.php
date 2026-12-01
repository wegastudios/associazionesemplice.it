<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

use App\Modules\Contabilita\Rules\FundWatchRules;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;

/**
 * Home (Bacheca del plugin): l'avviso quando rimborsi e spese documentate non coincidono nell'anno fiscale in corso
 * (FundReconciliation::alert, impostazione `watch_recon_alerts`) e le verifiche di fine anno fiscale (YearEndCheck).
 * Solo per chi vede la contabilità e i fondi; nulla con l'interruttore spento.
 */
final readonly class FundWatchHome implements HomeWidget
{
    public function __construct(
        private ExpenseFundService $expenses,
        private FundReconciliation $reconciliation,
        private Approvals $approvals,
        private YearEndCheck $yearEnd,
        private WatchSettings $settings,
    ) {}

    public function items(Operator $operator): array
    {
        if (! $this->expenses->enabled() || ! $operator->can(Ability::ViewAccounting) || ! $operator->can(Ability::ViewFunds)) {
            return [];
        }
        $out = [];
        $year = $this->yearEnd->yearOf(now('Europe/Rome')->toDateString());
        if ($year !== null && $this->settings->on('watch_recon_alerts')) {
            $gaps = array_values(array_filter(FundWatchRules::gaps($this->reconciliation->rows($year)),
                fn (array $r): bool => ! $this->approvals->isApproved($r['status'] === FundWatchRules::RECON_UNCOVERED ? 'recon_uncovered' : 'recon_unpaid', $r['person_id'], abs($r['diff']))));
            if ($gaps !== []) {
                $n = count($gaps);
                $uncovered = count(FundWatchRules::gaps($gaps, true));
                $out[] = HomeItem::todo('Rimborsi e spese non coincidono per '.$n.($n === 1 ? ' persona' : ' persone').' ('.$uncovered.' con rimborsi senza documenti)',
                    '/gestionale/fondi/spese?anno='.$year.'#quadratura', 'warn', 'A fine anno ogni rimborso deve corrispondere a spese documentate.', 40);
            }
        }
        $notice = $this->yearEnd->notice();
        if ($notice !== null) {
            $end = substr($notice['end'], 8, 2).'/'.substr($notice['end'], 5, 2).'/'.substr($notice['end'], 0, 4);
            $parts = implode('; ', array_map(static fn (array $i): string => $i['count'].' '.$i['label'], $notice['items']));
            $out[] = $notice['phase'] === 'fixed'
                ? HomeItem::todo('Verifiche di fine anno fiscale', '/gestionale/fondi/spese#discrepanze', 'danger',
                    'L\'anno finisce il '.$end.': conviene sistemare ora queste discrepanze, così non restano correzioni da fare dopo la chiusura ('.$parts.'). Ognuna si può anche approvare a mano per portarla al nuovo anno.', 30)
                : HomeItem::todo('Verifiche in vista della fine dell\'anno fiscale', '/gestionale/fondi/spese#discrepanze', 'warn', $end.': '.$parts.'.', 45);
        }

        return $out;
    }
}
