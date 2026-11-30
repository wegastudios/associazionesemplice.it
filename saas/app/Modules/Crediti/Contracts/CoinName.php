<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Contracts;

/**
 * Il nome della moneta interna scelto dall'associazione (dal plugin, CoinName): singolare e plurale, di partenza «AssoCredito» e
 * «AssoCrediti». Le frasi si scrivono senza articolo davanti al nome, perché il genere non si conosce («Saldo: 20 AssoCrediti»).
 */
final readonly class CoinName
{
    public const SINGULAR = 'AssoCredito';

    public const PLURAL = 'AssoCrediti';

    public function __construct(
        public string $singular = self::SINGULAR,
        public string $plural = self::PLURAL,
    ) {}

    /** «1 AssoCredito», «20 AssoCrediti», «-3 AssoCrediti». */
    public function n(int $n): string
    {
        return $n.' '.(abs($n) === 1 ? $this->singular : $this->plural);
    }
}
