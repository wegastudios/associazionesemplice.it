<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

use App\Modules\Sito\Spec\Profile;

/**
 * Cosa si chiede all'AI: il tipo di ente, il nome, le risposte del questionario e, se c'è, l'indicazione in parole del
 * cliente con la bozza attuale. Mai dati dei soci: solo testi che il cliente stesso ha scritto per il sito.
 */
final readonly class WriterRequest
{
    /**
     * @param  array<string, string>  $brief  risposte del questionario (chiave => testo)
     * @param  array<string, mixed>|null  $current  bozza attuale, se si rigenera
     */
    public function __construct(
        public Profile $profile,
        public string $orgName,
        public array $brief = [],
        public ?string $instruction = null,
        public ?array $current = null,
    ) {}
}
