<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

/**
 * Il risultato di una metrica: una tabella di soli numeri aggregati. Le righe sono anni, mesi, categorie, tipi o attività;
 * le colonne una o più misure con la stessa unità.
 */
final readonly class MetricTable
{
    public const COUNT = 'count';

    public const CENTS = 'cents';

    /**
     * @param  string  $rowHeader  intestazione della prima colonna (es. «Anno»)
     * @param  list<string>  $columns  intestazioni delle misure
     * @param  list<array{label: string, values: list<int|null>}>  $rows
     * @param  string  $unit  self::COUNT o self::CENTS
     * @param  bool  $series  le righe sono una serie nel tempo (si possono fare somma, media e variazione)
     * @param  bool  $people  i valori contano persone di una suddivisione: sotto 5 si mostra «meno di 5»
     */
    public function __construct(
        public string $rowHeader,
        public array $columns,
        public array $rows,
        public string $unit,
        public bool $series = false,
        public bool $people = false,
        public string $note = '',
    ) {}
}
