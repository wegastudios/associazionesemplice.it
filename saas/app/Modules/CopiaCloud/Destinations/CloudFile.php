<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Destinations;

/** Un file pronto da caricare: percorso in chiaro sul disco di lavoro, cartelle e nome nel cloud. */
final readonly class CloudFile
{
    /** @param  list<string>  $folders  dalla più esterna, già puliti */
    public function __construct(
        /** Identità della copia (fonte, documento e impronta): chi carica la usa per non creare doppioni se il giro si era interrotto. */
        public string $key,
        public array $folders,
        public string $name,
        public string $mime,
        public string $localPath,
        public int $bytes,
    ) {}
}
