<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

/**
 * I parametri già validati di una metrica. Gli anni sono quelli in cui il periodo comincia: l'anno fiscale 2025 di
 * un'associazione che parte a settembre va dal 1/9/2025 al 31/8/2026 (come app.fiscal_years.year).
 */
final readonly class MetricQuery
{
    /**
     * @param  list<int>  $years  anni in ordine crescente (per le serie)
     * @param  int  $year  un anno solo (per le metriche di un anno)
     * @param  string  $date  una data (Y-m-d), per le metriche «a una data»
     * @param  string|null  $kind  uno dei valori di Metric::kinds()
     * @param  int  $startMonth  mese d'inizio dell'anno fiscale (1-12)
     */
    public function __construct(
        public array $years,
        public int $year,
        public string $date,
        public ?string $kind,
        public int $startMonth,
    ) {}

    /**
     * Inizio e fine dell'anno fiscale che comincia nell'anno dato.
     *
     * @return array{from: string, to: string}
     */
    public function fiscalPeriod(int $year): array
    {
        $from = sprintf('%04d-%02d-01', $year, $this->startMonth);

        return ['from' => $from, 'to' => date('Y-m-d', (int) strtotime($from.' +1 year -1 day'))];
    }
}
