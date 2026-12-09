<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Il valore di una regola fiscale per l'associazione corrente, nel giorno indicato ($date «AAAA-MM-GG», null = oggi).
 * Per ora vale il valore di legge di partenza dichiarato dal modulo (FiscalRuleSet); quando l'ente potrà cambiarle
 * (pagina «Regole fiscali», con «valido dal», chi e quando) i moduli non cambiano. Una chiave non dichiarata, o letta
 * con il tipo sbagliato, è un errore di programma.
 */
interface FiscalRules
{
    /**
     * Le regole dichiarate dai moduli, per chiave.
     *
     * @return array<string, FiscalRule>
     */
    public function all(): array;

    /** Una regola di tipo cents, bp, days o months. */
    public function int(string $key, ?string $date = null): int;

    public function bool(string $key, ?string $date = null): bool;

    /** Una regola di tipo choice. */
    public function choice(string $key, ?string $date = null): string;
}
