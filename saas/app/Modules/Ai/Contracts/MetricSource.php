<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

/** Le metriche che un modulo mette a disposizione delle domande sui dati: si registra con il tag {@see self::TAG}. */
interface MetricSource
{
    public const TAG = 'ai.metric-sources';

    /** @return list<Metric> */
    public function metrics(): array;
}
