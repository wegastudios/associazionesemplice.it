<?php

declare(strict_types=1);

namespace App\Modules\Ai\Questions;

use App\Modules\Ai\Contracts\Metric;
use App\Modules\Ai\Contracts\MetricSource;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Operator;
use Illuminate\Contracts\Container\Container;

/** Le metriche dei moduli che l'operatore può usare: quelle del suo permesso e delle funzioni accese per l'associazione. */
final readonly class MetricCatalog
{
    public function __construct(private Container $app, private AddOns $addOns) {}

    /** @return array<string, Metric> */
    public function all(): array
    {
        $out = [];
        foreach ($this->app->tagged(MetricSource::TAG) as $source) {
            if ($source instanceof MetricSource) {
                foreach ($source->metrics() as $metric) {
                    $out[$metric->id()] = $metric;
                }
            }
        }

        return $out;
    }

    /** @return array<string, Metric> */
    public function forOperator(Operator $operator): array
    {
        return array_filter($this->all(), fn (Metric $m): bool => $operator->can($m->ability())
            && ($m->feature() === null || $this->addOns->enabled($m->feature(), $operator->orgId)));
    }
}
