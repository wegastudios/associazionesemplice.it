<?php

declare(strict_types=1);

namespace App\Modules\Sport\Rules;

/**
 * Classificazione sportiva di un'attività: lo sport (dall'elenco CONI, delibera n. 1730 del 23 febbraio 2023,
 * modificabile dall'associazione). Regole pure portate da SportCatalog del plugin: l'elenco salvato sta nelle
 * impostazioni dell'associazione (vedi SportCatalogService).
 *
 * L'elenco di base è quello del CONI; si possono aggiungere o togliere sport e tornare all'elenco di base.
 * Togliere uno sport dal menu non lo cancella dalle attività che già lo usano.
 */
final class SportCatalog
{
    public const MAX = 300;

    /**
     * Gli sport dell'elenco CONI di base (nome come nella delibera), in ordine alfabetico.
     *
     * @return list<string>
     */
    public static function defaults(): array
    {
        return [
            'Aikido', 'Alpinismo', 'Armi sportive da caccia', 'Arrampicata sportiva', 'Arti marziali', 'Atletica leggera', 'Attività subacquee',
            'Automobilismo', 'Badminton', 'Bandy', 'Baseball – Softball', 'Biathlon', 'Biliardo sportivo', 'Bob', 'Bocce', 'Body building', 'Bowling',
            'Bridge', 'Calcio', 'Canoa', 'Canottaggio', 'Canottaggio sedile fisso', 'Cheerleading', 'Ciclismo', 'Cinofilia', 'Cricket',
            'Cronometraggio', 'Dama', 'Danza sportiva', 'Fistball', 'Floorball', 'Football americano', 'Freccette', 'Ginnastica',
            'Giochi e sport tradizionali', 'Go', 'Golf', 'Hockey', 'Judo', 'Ju-Jitsu', 'Karate', 'Kendo', 'Kickboxing', 'Korfball', 'Lacrosse',
            'Lotta', 'Medicina dello sport', 'Minigolf', 'Motociclismo', 'Motonautica', 'Muay Thai', 'Netball', 'Orientamento', 'Palla tamburello',
            'Pallacanestro', 'Pallamano', 'Pallapugno', 'Pallavolo', 'Pelota basca', 'Pentathlon moderno', 'Pesca sportiva', 'Pesistica',
            'Powerlifting', 'Pugilato', 'Rafting', 'Rugby', 'Salvataggio (lifesaving)', 'Sambo', 'Scacchi', 'Scherma', 'Sci nautico e wakeboard',
            'Sepaktakraw', 'Skateboarding', 'Slittino e skeleton', 'Sport equestri', 'Sport e giochi sferistici', 'Squash e racquetball', 'Sumo',
            'Surf', 'Taekwondo', 'Tennis', 'Tennistavolo', 'Tiro a segno', 'Tiro a volo', "Tiro con l'arco", 'Tiro dinamico sportivo', 'Triathlon',
            'Turismo equestre', 'Twirling', 'Wushu',
        ];
    }

    /** Uno sport scritto in modo sensato (senza tag, al massimo 60 caratteri) oppure null se vuoto. */
    public static function clean(string $sport): ?string
    {
        $sport = trim((string) preg_replace('/\s+/u', ' ', strip_tags($sport)));
        $sport = mb_substr($sport, 0, 60);

        return $sport === '' ? null : $sport;
    }

    /**
     * Elenco pulito: senza vuoti né doppioni (maiuscole comprese), in ordine alfabetico.
     *
     * @param  array<mixed>  $list
     * @return list<string>
     */
    public static function normalize(array $list): array
    {
        $out = [];
        foreach ($list as $s) {
            $s = is_string($s) ? self::clean($s) : null;
            if ($s !== null) {
                $out[mb_strtolower($s)] = $s;
            }
        }
        $out = array_values($out);
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return array_slice($out, 0, self::MAX);
    }

    /**
     * Gli sport scritti in un testo (uno per riga, oppure separati da punto e virgola).
     *
     * @return list<string>
     */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\r\n;]+/', $text) ?: [] as $line) {
            $s = self::clean($line);
            if ($s !== null) {
                $out[] = $s;
            }
        }

        return $out;
    }

    /**
     * Aggiunge sport (uno per riga) all'elenco.
     *
     * @param  list<string>  $list
     * @return list<string>
     */
    public static function add(array $list, string $text): array
    {
        return self::normalize(array_merge($list, self::parse($text)));
    }

    /**
     * Toglie uno sport dall'elenco (senza badare alle maiuscole).
     *
     * @param  list<string>  $list
     * @return list<string>
     */
    public static function remove(array $list, string $sport): array
    {
        $key = mb_strtolower((string) self::clean($sport));

        return self::normalize(array_filter($list, static fn (string $s): bool => mb_strtolower($s) !== $key));
    }
}
