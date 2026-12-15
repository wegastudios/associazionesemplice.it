<?php

declare(strict_types=1);

namespace App\Modules\Core\Texts;

/**
 * Tipo di ente e termini per chi partecipa, dal plugin (Terms). I testi sono scritti per un'«associazione» con «soci»:
 * con un altro tipo di ente (comitato, circolo, onlus…) o un altro termine (iscritti, sostenitori…) si adattano da soli,
 * con gli articoli giusti («l'associazione» → «il comitato», «del socio» → «dell'iscritto», «ai soci» → «alle socie»).
 * Si cambiano solo parole intere (mai «soci» dentro «sociale»); indirizzi web, email e segnaposto {così} non si toccano.
 * Regole pure: le scelte dell'associazione le legge Core\Contracts\OrgTexts.
 *
 * @phpstan-type Gender 'f'|'m'
 */
final class Terms
{
    public const DEFAULT_ENTITY = 'associazione';

    public const DEFAULT_MEMBER = 'socio';

    /** Tipi di ente proposti: nome usato nei testi => genere. */
    public const ENTITIES = ['associazione' => 'f', 'ente no profit' => 'm', 'onlus' => 'f', 'comitato' => 'm', 'circolo' => 'm'];

    /** Termini per chi partecipa: singolare => [plurale, genere]. */
    public const MEMBERS = [
        'socio' => ['soci', 'm'],
        'iscritto' => ['iscritti', 'm'],
        'sostenitore' => ['sostenitori', 'm'],
        'componente' => ['componenti', 'm'],
        'socia' => ['socie', 'f'],
    ];

    /** Le due versioni pronte: tipo di ente e termine. */
    public const PRESETS = ['femminile' => ['associazione', 'socia'], 'maschile' => ['comitato', 'socio']];

    /** Un nome scritto dall'associazione: solo lettere, spazi, apostrofi e trattini. */
    public const NAME = '/^\p{L}[\p{L}\' -]{1,38}\p{L}$/u';

    /** Aggettivi e qualifiche che seguono il termine: maschile => femminile. */
    private const ADJECTIVES = [
        'fondatore' => 'fondatrice', 'fondatori' => 'fondatrici', 'ordinario' => 'ordinaria', 'ordinari' => 'ordinarie', 'sospeso' => 'sospesa', 'sospesi' => 'sospese',
        'iscritto' => 'iscritta', 'iscritti' => 'iscritte', 'volontario' => 'volontaria', 'volontari' => 'volontarie', 'e volontario' => 'e volontaria', 'e volontari' => 'e volontarie',
        'nuovo' => 'nuova', 'nuovi' => 'nuove', 'registrato' => 'registrata', 'registrati' => 'registrate', 'invitato' => 'invitata', 'invitati' => 'invitate',
    ];

    /** Articolo secondo genere, numero e iniziale (v = vocale, s = «lo/gli»), da solo o con una preposizione. */
    private const ARTICLES = [
        'sf' => ['' => 'la', 'di' => 'della', 'a' => 'alla', 'da' => 'dalla', 'in' => 'nella', 'su' => 'sulla'],
        'sfv' => ['' => "l'", 'di' => "dell'", 'a' => "all'", 'da' => "dall'", 'in' => "nell'", 'su' => "sull'"],
        'sm' => ['' => 'il', 'di' => 'del', 'a' => 'al', 'da' => 'dal', 'in' => 'nel', 'su' => 'sul'],
        'sms' => ['' => 'lo', 'di' => 'dello', 'a' => 'allo', 'da' => 'dallo', 'in' => 'nello', 'su' => 'sullo'],
        'smv' => ['' => "l'", 'di' => "dell'", 'a' => "all'", 'da' => "dall'", 'in' => "nell'", 'su' => "sull'"],
        'pf' => ['' => 'le', 'di' => 'delle', 'a' => 'alle', 'da' => 'dalle', 'in' => 'nelle', 'su' => 'sulle'],
        'pm' => ['' => 'i', 'di' => 'dei', 'a' => 'ai', 'da' => 'dai', 'in' => 'nei', 'su' => 'sui'],
        'pms' => ['' => 'gli', 'di' => 'degli', 'a' => 'agli', 'da' => 'dagli', 'in' => 'negli', 'su' => 'sugli'],
    ];

    /**
     * Righe «a;b;c» (una per riga) in campi puliti; le righe incomplete si saltano.
     *
     * @return list<list<string>>
     */
    public static function parseLines(string $text, int $fields): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $parts = array_slice(array_map(trim(...), explode(';', $line)), 0, $fields);
            if (count($parts) === $fields && ! in_array('', $parts, true)) {
                $out[] = $parts;
            }
        }

        return $out;
    }

    /** @return array<string, Gender> nome => genere: di serie e aggiunti dall'associazione */
    public static function entities(string $custom = ''): array
    {
        $out = self::ENTITIES;
        foreach (self::parseLines($custom, 2) as $l) {
            $out[mb_strtolower($l[0] ?? '')] = self::gender($l[1] ?? '');
        }

        return $out;
    }

    /** @return array<string, array{0: string, 1: Gender}> singolare => [plurale, genere] */
    public static function members(string $custom = ''): array
    {
        $out = self::MEMBERS;
        foreach (self::parseLines($custom, 3) as $l) {
            $out[mb_strtolower($l[0] ?? '')] = [mb_strtolower($l[1] ?? ''), self::gender($l[2] ?? '')];
        }

        return $out;
    }

    /**
     * Una parola con il suo articolo, da solo o articolato con una preposizione.
     *
     * @param  Gender  $gender
     * @param  ''|'di'|'a'|'da'|'in'|'su'  $prep
     */
    public static function withArticle(string $word, string $gender, bool $plural, string $prep = ''): string
    {
        if ($plural) {
            $kind = $gender === 'f' ? 'pf' : (self::vowel($word) || self::special($word) ? 'pms' : 'pm');
        } elseif ($gender === 'f') {
            $kind = self::vowel($word) ? 'sfv' : 'sf';
        } else {
            $kind = self::vowel($word) ? 'smv' : (self::special($word) ? 'sms' : 'sm');
        }
        $article = self::ARTICLES[$kind][$prep];

        return $article.(str_ends_with($article, "'") ? '' : ' ').$word;
    }

    /**
     * Articolo indeterminativo: un, uno, una, un'.
     *
     * @param  Gender  $gender
     */
    public static function indefinite(string $word, string $gender): string
    {
        if ($gender === 'f') {
            return self::vowel($word) ? "un'".$word : 'una '.$word;
        }

        return (self::special($word) ? 'uno ' : 'un ').$word;
    }

    /**
     * Frasi di partenza => sostituzioni per un ente e un termine. Vuoto se sono quelli di serie.
     *
     * @param  Gender  $entityGender
     * @param  Gender  $memberGender
     * @return array<string, string>
     */
    public static function map(string $entity, string $entityGender, string $one, string $many, string $memberGender): array
    {
        $map = [];
        if ($entity !== self::DEFAULT_ENTITY || $entityGender !== 'f') {
            $these = $entityGender === 'm' ? 'questo '.$entity : (self::vowel($entity) ? "quest'".$entity : 'questa '.$entity);
            $map = [
                "l'associazione" => self::withArticle($entity, $entityGender, false),
                "dell'associazione" => self::withArticle($entity, $entityGender, false, 'di'),
                "all'associazione" => self::withArticle($entity, $entityGender, false, 'a'),
                "dall'associazione" => self::withArticle($entity, $entityGender, false, 'da'),
                "nell'associazione" => self::withArticle($entity, $entityGender, false, 'in'),
                "sull'associazione" => self::withArticle($entity, $entityGender, false, 'su'),
                "un'associazione" => self::indefinite($entity, $entityGender),
                "quest'associazione" => $these,
                'associazione' => $entity,
            ];
        }
        if ($one !== self::DEFAULT_MEMBER || $many !== 'soci' || $memberGender !== 'm') {
            $f = $memberGender === 'f';
            $map += [
                'il socio' => self::withArticle($one, $memberGender, false),
                'del socio' => self::withArticle($one, $memberGender, false, 'di'),
                'al socio' => self::withArticle($one, $memberGender, false, 'a'),
                'dal socio' => self::withArticle($one, $memberGender, false, 'da'),
                'nel socio' => self::withArticle($one, $memberGender, false, 'in'),
                'sul socio' => self::withArticle($one, $memberGender, false, 'su'),
                'un socio' => self::indefinite($one, $memberGender),
                // Nel plugin «un altro socio» diventava «un altra socia»: qui l'articolo segue il genere.
                'un altro socio' => ($f ? "un'altra " : 'un altro ').$one,
                'questo socio' => ($f ? 'questa ' : 'questo ').$one,
                'nuovo socio' => ($f ? 'nuova ' : 'nuovo ').$one,
                'altro socio' => ($f ? 'altra ' : 'altro ').$one,
                'i soci' => self::withArticle($many, $memberGender, true),
                'dei soci' => self::withArticle($many, $memberGender, true, 'di'),
                'ai soci' => self::withArticle($many, $memberGender, true, 'a'),
                'dai soci' => self::withArticle($many, $memberGender, true, 'da'),
                'nei soci' => self::withArticle($many, $memberGender, true, 'in'),
                'sui soci' => self::withArticle($many, $memberGender, true, 'su'),
                'tutti i soci' => ($f ? 'tutte ' : 'tutti ').self::withArticle($many, $memberGender, true),
                'altri soci' => ($f ? 'altre ' : 'altri ').$many,
                'nuovi soci' => ($f ? 'nuove ' : 'nuovi ').$many,
            ];
            if ($f) {
                foreach (self::ADJECTIVES as $male => $female) {
                    $plural = str_ends_with($male, 'i');
                    $map[($plural ? 'soci ' : 'socio ').$male] = ($plural ? $many : $one).' '.$female;
                }
            }
            $map['socio'] = $one;
            $map['soci'] = $many;
        }
        foreach ($map as $from => $to) {
            $map[self::ucfirst($from)] = self::ucfirst($to);
        }

        return $map;
    }

    /**
     * Applica una mappa a un testo: solo parole intere, fuori da indirizzi web, email e segnaposto.
     *
     * @param  array<string, string>  $map
     */
    public static function apply(string $text, array $map): string
    {
        if ($map === [] || $text === '') {
            return $text;
        }
        $keys = array_keys($map);
        usort($keys, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $words = '/(?<![\p{L}\p{N}])('.implode('|', array_map(static fn (string $k): string => preg_quote($k, '/'), $keys)).')(?![\p{L}\p{N}])/u';
        // L'apostrofo tipografico vale come quello semplice: «dell’associazione».
        $text = preg_replace('/’(?=associazione)/iu', "'", $text) ?? $text;
        $parts = preg_split('#(https?://\S+|[\w.+\-]+@[\w\-]+\.[\w.\-]+|\{[a-z_]+\})#u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $text;
        }
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0 && $part !== '') {
                $parts[$i] = preg_replace_callback($words, static fn (array $m): string => $map[$m[1]] ?? $m[0], $part) ?? $part;
            }
        }

        return implode('', $parts);
    }

    /** @return Gender */
    private static function gender(string $g): string
    {
        return mb_strtolower(trim($g)) === 'f' ? 'f' : 'm';
    }

    private static function ucfirst(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)).mb_substr($s, 1);
    }

    private static function vowel(string $word): bool
    {
        // Si dice «la onlus», non «l'onlus».
        return mb_strtolower($word) !== 'onlus' && preg_match('/^[aeiouàèéìòùh]/iu', $word) === 1;
    }

    /** Maschili con «lo/gli»: z, gn, ps, x, y, s + consonante. */
    private static function special(string $word): bool
    {
        return preg_match('/^(z|gn|ps|x|y|s[^aeiouàèéìòù\W])/iu', $word) === 1;
    }
}
