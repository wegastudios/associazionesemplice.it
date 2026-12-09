<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use InvalidArgumentException;

/**
 * Una regola fiscale che l'ente può cambiare (principio del titolare, 9/12/2026: «le leggi cambiano»): soglia,
 * percentuale, termine, modalità o regime. Il valore di partenza è quello di legge scritto dal modulo, con la sua fonte,
 * sempre da far controllare ai consulenti.
 *
 * Tipi: cents (importo in centesimi), bp (percentuale in centesimi di punto, 10000 = 100%), days, months, bool, choice
 * (uno dei valori di $choices).
 */
final readonly class FiscalRule
{
    public const TYPES = ['cents', 'bp', 'days', 'months', 'bool', 'choice'];

    /**
     * @param  int|bool|string  $default  il valore di legge di partenza
     * @param  array<string, string>  $choices  valore => etichetta, solo per «choice»
     */
    public function __construct(
        public string $key,
        public string $section,
        public string $label,
        public string $type,
        public int|bool|string $default,
        public string $source,
        public ?int $min = null,
        public ?int $max = null,
        public array $choices = [],
    ) {
        if (preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $key) !== 1) {
            throw new InvalidArgumentException('Chiave di regola fiscale non valida: '.$key);
        }
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Tipo di regola fiscale non valido: '.$type);
        }
        if (! $this->accepts($default)) {
            throw new InvalidArgumentException('Valore di partenza non valido per '.$key);
        }
    }

    /** Il valore va bene per questa regola (tipo, minimo, massimo, scelte)? */
    public function accepts(mixed $value): bool
    {
        return match ($this->type) {
            'bool' => is_bool($value),
            'choice' => is_string($value) && array_key_exists($value, $this->choices),
            default => is_int($value) && ($this->min === null || $value >= $this->min) && ($this->max === null || $value <= $this->max),
        };
    }
}
