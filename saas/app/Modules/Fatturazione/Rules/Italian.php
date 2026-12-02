<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Rules;

/** Controlli sui dati anagrafici italiani e pulizia dei testi per lo schema FatturaPA. */
final class Italian
{
    /** Partita IVA italiana: 11 cifre con cifra di controllo (algoritmo di Luhn dell'Agenzia delle Entrate). */
    public static function vatIdValid(string $vat): bool
    {
        if (preg_match('/^\d{11}$/', $vat) !== 1) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $d = (int) $vat[$i];
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return (10 - $sum % 10) % 10 === (int) $vat[10];
    }

    /** Codice fiscale: 16 caratteri (persona) o 11 cifre (ente). Solo la forma, non la cifra di controllo. */
    public static function fiscalCodeShape(string $cf): bool
    {
        return preg_match('/^[A-Z0-9]{16}$/', $cf) === 1 || preg_match('/^\d{11}$/', $cf) === 1;
    }

    /**
     * Lo schema accetta solo caratteri Latin-1: sostituisce gli apici e i trattini tipografici, l'euro e i puntini,
     * toglie il resto e le interruzioni di riga, e comprime gli spazi.
     */
    public static function latin(string $text): string
    {
        $text = strtr($text, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{20AC}" => 'EUR', "\u{2026}" => '...', "\u{00A0}" => ' ',
            "\n" => ' ', "\r" => ' ', "\t" => ' ',
        ]);
        $text = preg_replace('/[^\x{20}-\x{7E}\x{A0}-\x{FF}]/u', '', $text) ?? '';
        $text = preg_replace('/ {2,}/', ' ', $text) ?? '';

        return trim($text);
    }
}
