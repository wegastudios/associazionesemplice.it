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
 * (uno dei valori di $choices), list (elenco di voci con un nome libero, che l'ente aggiunge, rinomina, accende e spegne;
 * titolare 10/12/2026). Ogni voce ha una chiave stabile: i dati già registrati la tengono anche se il nome cambia.
 *
 * @phpstan-type Item array{key: string, label: string, active: bool}
 */
final readonly class FiscalRule
{
    public const TYPES = ['cents', 'bp', 'days', 'months', 'bool', 'choice', 'list'];

    /** Al massimo tante voci in un elenco, e tanti caratteri nel nome di una voce. */
    public const MAX_ITEMS = 50;

    public const MAX_LABEL = 80;

    /**
     * @param  int|bool|string|list<Item>  $default  il valore di legge di partenza
     * @param  array<string, string>  $choices  valore => etichetta, solo per «choice»
     * @param  array<string, int|bool|string>  $byKind  tipologia dell'ente («ente.kind»: aps, odv, asd, ets…) => valore di
     *                                                  partenza, dove è diverso da $default; non per gli elenchi
     */
    public function __construct(
        public string $key,
        public string $section,
        public string $label,
        public string $type,
        public int|bool|string|array $default,
        public string $source,
        public ?int $min = null,
        public ?int $max = null,
        public array $choices = [],
        public array $byKind = [],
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
        foreach ($byKind as $kind => $value) {
            if ($type === 'list' || ! $this->accepts($value)) {
                throw new InvalidArgumentException('Valore di partenza non valido per '.$key.' ('.$kind.')');
            }
        }
    }

    /**
     * Il valore di partenza per la tipologia dell'ente (titolare 10/12/2026).
     *
     * @return int|bool|string|list<Item>
     */
    public function defaultFor(?string $kind): int|bool|string|array
    {
        return $kind === null ? $this->default : ($this->byKind[$kind] ?? $this->default);
    }

    /** Il valore va bene per questa regola (tipo, minimo, massimo, scelte)? */
    public function accepts(mixed $value): bool
    {
        return match ($this->type) {
            'bool' => is_bool($value),
            'choice' => is_string($value) && array_key_exists($value, $this->choices),
            'list' => self::items($value) !== null,
            default => is_int($value) && ($this->min === null || $value >= $this->min) && ($this->max === null || $value <= $this->max),
        };
    }

    /**
     * Le voci di un elenco, o null se il valore non è un elenco valido (chiavi e nomi unici, nomi non vuoti).
     *
     * @return list<Item>|null
     */
    public static function items(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > self::MAX_ITEMS) {
            return null;
        }
        $items = [];
        $labels = [];
        foreach ($value as $v) {
            if (! is_array($v)) {
                return null;
            }
            $key = $v['key'] ?? null;
            $label = $v['label'] ?? null;
            $active = $v['active'] ?? null;
            if (! is_string($key) || ! is_string($label) || ! is_bool($active)) {
                return null;
            }
            $same = mb_strtolower(trim($label));
            if (preg_match('/^[a-z0-9_]{1,40}$/D', $key) !== 1 || $same === '' || mb_strlen($label) > self::MAX_LABEL
                || in_array($key, array_column($items, 'key'), true) || in_array($same, $labels, true)) {
                return null;
            }
            $labels[] = $same;
            $items[] = ['key' => $key, 'label' => $label, 'active' => $active];
        }

        return $items;
    }
}
