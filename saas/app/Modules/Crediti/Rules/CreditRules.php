<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Rules;

use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Contracts\Credits;

/** Regole della moneta interna senza database (dal plugin, CreditRules e CoinName): pacchetti in vendita e nome della moneta. */
final class CreditRules
{
    public const MAX_PACKS = 12;

    public const NAME_MAX = 24;

    /**
     * Pacchetti dal testo del modulo, uno per riga: «10 = 10,00» (quantità = prezzo in euro). Ordinati per quantità.
     *
     * @return list<array{credits: int, price_cents: int}>
     *
     * @throws CreditError
     */
    public static function parsePacks(string $text): array
    {
        $out = [];
        $seen = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = $n + 1;
            if (preg_match('/^(\d{1,6})\s*(?:[^\d=:]{0,30})?\s*[=:]\s*(\d+(?:[.,]\d{1,2})?)\s*€?$/iu', $line, $m) !== 1) {
                throw new CreditError('Pacchetti, riga '.$row.': scrivi ad esempio «10 = 10,00» (quantità = prezzo in euro).');
            }
            $credits = (int) $m[1];
            $price = (int) round((float) str_replace(',', '.', $m[2]) * 100);
            if ($credits < 1 || $credits > Credits::MAX) {
                throw new CreditError('Pacchetti, riga '.$row.': la quantità va da 1 a '.Credits::MAX.'.');
            }
            if ($price < 1) {
                throw new CreditError('Pacchetti, riga '.$row.': il prezzo deve essere maggiore di zero.');
            }
            // Online si paga almeno 0,50 € (decisione dell'Audit, 30/11/2026): un pacchetto più basso non si salva.
            if ($price < 50) {
                throw new CreditError('Pacchetti, riga '.$row.': il prezzo deve essere almeno 0,50 €, il minimo dei pagamenti online.');
            }
            if (isset($seen[$credits])) {
                throw new CreditError('Pacchetti, riga '.$row.': c\'è già un pacchetto con questa quantità ('.$credits.').');
            }
            $seen[$credits] = true;
            $out[] = ['credits' => $credits, 'price_cents' => $price];
        }
        if (count($out) > self::MAX_PACKS) {
            throw new CreditError('Al massimo '.self::MAX_PACKS.' pacchetti.');
        }
        usort($out, static fn (array $a, array $b): int => $a['credits'] <=> $b['credits']);

        return $out;
    }

    /**
     * I pacchetti come testo del modulo (l'inverso di parsePacks).
     *
     * @param  list<array{credits: int, price_cents: int}>  $packs
     */
    public static function packsText(array $packs): string
    {
        return implode("\n", array_map(static fn (array $p): string => $p['credits'].' = '.intdiv($p['price_cents'], 100).','.sprintf('%02d', $p['price_cents'] % 100), $packs));
    }

    /**
     * Il nome scritto nel modulo, pulito. Vuoto = nome di partenza.
     *
     * @throws CreditError
     */
    public static function cleanName(string $name): string
    {
        if (str_contains($name, '€') || preg_match('/[<>{}]/', $name) === 1) {
            throw new CreditError('Nel nome della moneta non si usano il simbolo dell\'euro né i caratteri < > { }.');
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            return '';
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new CreditError('Il nome della moneta può avere al massimo '.self::NAME_MAX.' caratteri.');
        }
        if (preg_match('/\p{L}/u', $name) !== 1) {
            throw new CreditError('Il nome della moneta deve contenere almeno una lettera.');
        }

        return $name;
    }

    /** Un avviso se il nome somiglia a una valuta vera ('' se no). */
    public static function nameWarning(string $name): string
    {
        return preg_match('/\b(euro|eur|dollar\w*|usd|bitcoin|btc|sterlin\w*|franch\w*)\b|\$/iu', $name) === 1
            ? 'Attenzione: «'.$name.'» somiglia a una valuta vera. Chi legge potrebbe pensare a denaro: meglio un nome che non si confonda.'
            : '';
    }
}
