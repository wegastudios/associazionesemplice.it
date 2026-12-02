<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/** Un campo di una sezione: tipo, lunghezza massima, obbligatorietà. Le liste hanno i campi dei loro elementi. */
final readonly class Field
{
    /**
     * @param  list<string>  $options  valori ammessi (solo Choice)
     * @param  array<string, Field>  $items  campi di ogni elemento (solo Items)
     */
    private function __construct(
        public FieldKind $kind,
        public int $max = 0,
        public bool $required = false,
        public array $options = [],
        public array $items = [],
    ) {}

    public static function text(int $max, bool $required = false): self
    {
        return new self(FieldKind::Text, $max, $required);
    }

    public static function long(int $max, bool $required = false): self
    {
        return new self(FieldKind::Long, $max, $required);
    }

    public static function image(bool $required = false): self
    {
        return new self(FieldKind::Image, 0, $required);
    }

    public static function link(bool $required = false): self
    {
        return new self(FieldKind::Link, 500, $required);
    }

    public static function flag(): self
    {
        return new self(FieldKind::Flag);
    }

    /** @param  list<string>  $options */
    public static function choice(array $options, bool $required = false): self
    {
        return new self(FieldKind::Choice, 0, $required, $options);
    }

    /** @param  array<string, Field>  $items */
    public static function items(int $maxItems, array $items, bool $required = false): self
    {
        return new self(FieldKind::Items, $maxItems, $required, [], $items);
    }
}
