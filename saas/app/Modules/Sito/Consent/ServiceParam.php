<?php

declare(strict_types=1);

namespace App\Modules\Sito\Consent;

/** Un valore che l'ente inserisce per un servizio (per esempio l'ID di misurazione): sempre validato con un'espressione fissa. */
final readonly class ServiceParam
{
    /** @param  string  $pattern  espressione regolare senza delimitatori né ancore (vengono aggiunte qui) */
    public function __construct(
        public string $key,
        public string $label,
        public string $pattern,
        public ?string $default = null,
    ) {}

    public function accepts(string $value): bool
    {
        return preg_match('#^(?:'.$this->pattern.')$#D', $value) === 1;
    }
}
