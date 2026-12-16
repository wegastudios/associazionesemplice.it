<?php

declare(strict_types=1);

namespace App\Modules\Ai\Vendors;

use RuntimeException;

/** Traduce lo stato HTTP del fornitore in un messaggio leggibile, senza mai riportare il corpo della risposta. */
final class Failures
{
    /** @throws RuntimeException */
    public static function check(int $status): void
    {
        if ($status >= 200 && $status < 300) {
            return;
        }

        throw new RuntimeException(match (true) {
            $status === 401, $status === 403 => 'La chiave non è valida o non ha i permessi.',
            $status === 404 => 'Il modello scelto non è disponibile con questa chiave.',
            $status === 429 => 'Il fornitore ha rifiutato per troppe richieste o credito esaurito.',
            default => "Il fornitore ha risposto con un errore ({$status}).",
        });
    }

    public static function incomplete(): RuntimeException
    {
        return new RuntimeException('La risposta del fornitore era troppo lunga ed è arrivata incompleta.');
    }

    public static function refused(): RuntimeException
    {
        return new RuntimeException('Il fornitore ha rifiutato questa richiesta.');
    }

    /**
     * Il testo da una risposta che può essere una stringa o un elenco di blocchi: i blocchi si riconoscono dal tipo, perché
     * prima del testo può esserci il ragionamento.
     *
     * @throws RuntimeException se di testo non ce n'è
     */
    public static function text(mixed $content): string
    {
        $text = is_string($content) ? $content : '';
        foreach (is_array($content) ? $content : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }
        if (trim($text) === '') {
            throw new RuntimeException('Il fornitore ha risposto in un formato inatteso.');
        }

        return $text;
    }

    /**
     * Gli identificativi di un elenco di modelli; se il formato non è quello atteso lancia un errore leggibile.
     *
     * @return list<string>
     *
     * @throws RuntimeException
     */
    public static function ids(mixed $items, string $key): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && is_string($item[$key] ?? null) && $item[$key] !== '') {
                $out[] = $item[$key];
            }
        }
        if ($out === []) {
            throw new RuntimeException("L'elenco dei modelli non è nel formato atteso.");
        }

        return $out;
    }
}
