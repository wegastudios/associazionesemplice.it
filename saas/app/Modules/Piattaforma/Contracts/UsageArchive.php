<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Contracts;

/** I conteggi d'uso passati in CSV, un file al mese: solo numeri, senza persone né associazioni. */
interface UsageArchive
{
    /** Dopo questi mesi i conteggi si cancellano ovunque, anche nella copia esterna. */
    public const TOTAL_MONTHS = 48;

    /** @return list<string> mesi in archivio (AAAA-MM), dal più recente */
    public function months(): array;

    /** Il CSV in chiaro di un mese, o null se non c'è. */
    public function read(string $month): ?string;
}
