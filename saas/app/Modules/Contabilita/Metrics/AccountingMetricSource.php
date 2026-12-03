<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Metrics;

use App\Modules\Ai\Contracts\DefinedMetric;
use App\Modules\Ai\Contracts\MetricQuery;
use App\Modules\Ai\Contracts\MetricSource;
use App\Modules\Ai\Contracts\MetricTable;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;

/** Metriche della contabilità per le domande sui dati (saas/docs/AI.md). */
final readonly class AccountingMetricSource implements MetricSource
{
    public function __construct(private AccountingMetrics $m) {}

    public function metrics(): array
    {
        $view = Ability::ViewAccounting;

        return [
            new DefinedMetric('ledger.totals', 'Entrate, uscite e risultato', 'Totale delle entrate, delle uscite e risultato (avanzo o disavanzo) di ogni anno fiscale, dal rendiconto per cassa. È il «giro d\'affari» dell\'associazione.', $view, ['years'], fn (MetricQuery $q): MetricTable => $this->m->totalsByYear($q)),
            new DefinedMetric('ledger.monthly', 'Entrate e uscite per mese', 'Entrate e uscite mese per mese dentro un anno fiscale.', $view, ['year'], fn (MetricQuery $q): MetricTable => $this->m->monthly($q)),
            new DefinedMetric('ledger.by_category', 'Entrate o uscite per categoria', 'Entrate oppure uscite di un anno fiscale divise per categoria.', $view, ['year', 'kind'], fn (MetricQuery $q): MetricTable => $this->m->byCategory($q), ['income' => 'entrate', 'expense' => 'uscite']),
            new DefinedMetric('statement.sections', 'Rendiconto per sezione', 'Il rendiconto per cassa (Mod. D) di un anno fiscale: totali per sezione e risultato.', $view, ['year'], fn (MetricQuery $q): MetricTable => $this->m->sections($q)),
            new DefinedMetric('accounts.balances', 'Saldo dei conti', 'Saldo di oggi di cassa, banca e altri conti, e il totale.', $view, [], fn (MetricQuery $q): MetricTable => $this->m->balances()),
            new DefinedMetric('ledger.membership_fees', 'Quote associative incassate', 'Quote associative incassate in ogni anno fiscale.', $view, ['years'], fn (MetricQuery $q): MetricTable => $this->m->kindByYear($q, 'membership', 'Quote associative')),
            new DefinedMetric('ledger.donations', 'Erogazioni liberali', 'Erogazioni liberali e donazioni ricevute in ogni anno fiscale.', $view, ['years'], fn (MetricQuery $q): MetricTable => $this->m->kindByYear($q, 'donation', 'Erogazioni liberali')),
            new DefinedMetric('activities.results', 'Risultato per attività', 'Entrate, uscite e margine di ogni corso, evento o attività (centro di costo) in un anno fiscale.', $view, ['year'], fn (MetricQuery $q): MetricTable => $this->m->activities($q)),
            new DefinedMetric('budget.compare', 'Preventivo e consuntivo', 'Il bilancio preventivo di un anno fiscale confrontato con il consuntivo, voce per voce.', $view, ['year'], fn (MetricQuery $q): MetricTable => $this->m->budget($q), feature: Feature::Budget),
        ];
    }
}
