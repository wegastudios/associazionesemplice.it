<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Il valore di una regola fiscale per l'associazione corrente, nel giorno indicato ($date «AAAA-MM-GG», null = oggi).
 * Per ora vale il valore di legge di partenza dichiarato dal modulo (FiscalRuleSet); quando l'ente potrà cambiarle
 * (pagina «Regole fiscali», con «valido dal», chi e quando) i moduli non cambiano. Una chiave non dichiarata, o letta
 * con il tipo sbagliato, è un errore di programma.
 *
 * @phpstan-import-type Item from FiscalRule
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

    /**
     * Una regola di tipo list: tutte le voci che valgono quel giorno, spente comprese. Per una scelta nuova si usano solo
     * quelle con «active».
     *
     * @return list<Item>
     */
    public function items(string $key, ?string $date = null): array;

    /**
     * Chiave => nome di ogni voce dell'elenco, qualunque sia il «valido dal» e anche a interruttore spento: per mostrare
     * ed esportare i dati già registrati con una voce dell'ente.
     *
     * @return array<string, string>
     */
    public function itemLabels(string $key): array;
}
