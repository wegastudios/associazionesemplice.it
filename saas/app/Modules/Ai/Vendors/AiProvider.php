<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use RuntimeException;
use SensitiveParameter;

/** Un fornitore di AI raggiungibile con la chiave dell'associazione. Nessun prezzo, nessun costo nostro. */
interface AiProvider
{
    public static function id(): string;

    public static function label(): string;

    /**
     * Lista breve di modelli proposti (il primo è quello di partenza).
     *
     * @return list<string>
     */
    public static function models(): array;

    /**
     * Manda una richiesta e restituisce il testo della risposta.
     *
     * @throws RuntimeException con un messaggio leggibile (mai la chiave né il corpo della risposta)
     */
    public function complete(#[SensitiveParameter] string $apiKey, string $model, string $system, string $user, bool $json = true): string;

    /**
     * L'elenco dei modelli che il fornitore offre a questa chiave (identificativi, non ancora filtrati).
     *
     * @return list<string>
     *
     * @throws RuntimeException con un messaggio leggibile, anche se il formato della risposta non è quello atteso
     */
    public function listModels(#[SensitiveParameter] string $apiKey): array;
}
