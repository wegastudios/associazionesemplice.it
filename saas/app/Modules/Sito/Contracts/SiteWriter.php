<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

use RuntimeException;

/**
 * Chi scrive la specifica del sito. Il fornitore AI sta dietro questa interfaccia e si sostituisce senza toccare il resto:
 * restituisce una specifica che poi passa SEMPRE dal validatore (un'uscita non valida è rifiutata, non pubblicata).
 */
interface SiteWriter
{
    /**
     * @return array<string, mixed>
     *
     * @throws RuntimeException se il fornitore non risponde o l'uscita è inutilizzabile
     */
    public function write(WriterRequest $request): array;
}
