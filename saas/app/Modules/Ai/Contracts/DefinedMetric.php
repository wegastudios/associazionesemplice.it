<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Feature;
use Closure;
use InvalidArgumentException;

/** Una metrica dichiarata con i suoi dati e il calcolo: il modo comodo per i moduli di scrivere una {@see Metric}. */
final readonly class DefinedMetric implements Metric
{
    /** I parametri che una metrica può usare. */
    public const PARAMS = ['years', 'year', 'date', 'kind'];

    /**
     * @param  list<string>  $params
     * @param  array<string, string>  $kinds
     * @param  Closure(MetricQuery): MetricTable  $run
     */
    public function __construct(
        private string $id,
        private string $label,
        private string $description,
        private Ability $ability,
        private array $params,
        private Closure $run,
        private array $kinds = [],
        private ?Feature $feature = null,
    ) {
        if (preg_match('/^[a-z_]+(\.[a-z_]+)+$/', $id) !== 1) {
            throw new InvalidArgumentException("Identificativo della metrica non valido: {$id}.");
        }
        if (array_diff($params, self::PARAMS) !== []) {
            throw new InvalidArgumentException("Parametri sconosciuti nella metrica {$id}.");
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function ability(): Ability
    {
        return $this->ability;
    }

    public function feature(): ?Feature
    {
        return $this->feature;
    }

    public function params(): array
    {
        return $this->params;
    }

    /** @return array<string, string> */
    public function kinds(): array
    {
        return $this->kinds;
    }

    public function run(MetricQuery $query): MetricTable
    {
        return ($this->run)($query);
    }
}
