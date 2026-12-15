<?php

declare(strict_types=1);

namespace App\Modules\Core\Texts;

use RuntimeException;

/**
 * I testi che un'associazione può cambiare: un elenco esplicito (resources/testi/catalogo.json), letto qui e dalla
 * compilazione delle pagine (resources/js/testi/trasforma.js). Ciò che non c'è non si cambia e non prende nemmeno i
 * termini: informative, consensi, condizioni, regolamento, ricevute, diciture fiscali, verbali e deleghe restano fuori
 * (lo verifica TextCatalogTest). Un testo nuovo si aggiunge lì, uguale a com'è scritto nel codice.
 *
 * @phpstan-type Entry array{key: string, group: string, web: bool, text: string, note: string}
 */
final class TextCatalog
{
    /** @var array<string, Entry>|null per chiave, nell'ordine del file */
    private static ?array $entries = null;

    /** @return array<string, Entry> */
    public static function all(): array
    {
        return self::$entries ??= self::read(resource_path('testi/catalogo.json'));
    }

    /**
     * I segnaposto di un testo, senza doppioni.
     *
     * @return list<string>
     */
    public static function placeholders(string $text): array
    {
        preg_match_all('/\{[a-z_]+\}/', $text, $m);

        return array_values(array_unique($m[0]));
    }

    /**
     * I segnaposto del testo di partenza che mancano in quello scritto dall'associazione.
     *
     * @return list<string>
     */
    public static function missing(string $original, string $custom): array
    {
        return array_values(array_diff(self::placeholders($original), self::placeholders($custom)));
    }

    /** @return array<string, Entry> */
    private static function read(string $path): array
    {
        $rows = json_decode((string) file_get_contents($path), true, 4, JSON_THROW_ON_ERROR);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $key = is_array($r) ? ($r['chiave'] ?? null) : null;
            $text = is_array($r) ? ($r['testo'] ?? null) : null;
            $group = is_array($r) ? ($r['gruppo'] ?? null) : null;
            $note = is_array($r) ? ($r['nota'] ?? '') : '';
            if (! is_array($r) || ! is_string($key) || ! is_string($text) || ! is_string($group) || ! is_string($note) || isset($out[$key])) {
                throw new RuntimeException('Catalogo dei testi non valido: '.(is_string($key) ? $key : '(senza chiave)'));
            }
            $out[$key] = ['key' => $key, 'group' => $group, 'web' => ($r['posto'] ?? null) === 'web', 'text' => $text, 'note' => $note];
        }

        return $out;
    }
}
