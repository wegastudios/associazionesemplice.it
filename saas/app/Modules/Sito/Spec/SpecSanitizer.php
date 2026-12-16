<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/**
 * Sistema, prima del controllo rigido, i dettagli che l'AI sbaglia spesso: chiavi sconosciute, testi oltre il massimo,
 * link non ammessi, immagini inventate, varianti fuori scala, sezioni «transparency». Non indovina mai un contenuto:
 * toglie ciò che non si può usare e rimette le immagini già scelte dal cliente. Quel che resta non valido
 * (un campo obbligatorio mancante, la pagina «home» assente) lo scarta il validatore, come prima.
 */
final class SpecSanitizer
{
    /**
     * @param  array<mixed>  $spec  la proposta dell'AI
     * @param  array<mixed>  $current  la bozza di prima (per immagini e sezioni che non si toccano)
     * @return array<string, mixed>
     */
    public static function clean(array $spec, array $current): array
    {
        $spec = self::keep($spec, ['version', 'profile', 'theme', 'site', 'action', 'pages']);
        if (isset($spec['theme'])) {
            $spec['theme'] = is_array($spec['theme']) ? self::keep($spec['theme'], ['palette', 'font', 'primary']) : null;
        }
        if (isset($spec['site']) && is_array($spec['site'])) {
            $site = self::keep($spec['site'], ['name', 'tagline', 'whatsapp', 'logo']);
            foreach (['name' => 120, 'tagline' => 160] as $key => $max) {
                if (array_key_exists($key, $site)) {
                    $site = self::set($site, $key, self::text($site[$key], $max));
                }
            }
            unset($site['logo']);
            $spec['site'] = $site;
        }
        if (isset($spec['action'])) {
            $spec['action'] = self::action($spec['action']);
            if ($spec['action'] === null) {
                unset($spec['action']);
            }
        }
        $spec['pages'] = self::pages($spec['pages'] ?? null, $current);

        /** @var array<string, mixed> $spec */
        return $spec;
    }

    /**
     * Il percorso di ogni errore e il suo tipo, senza testi: niente di ciò che ha scritto l'AI o il cliente finisce
     * in un registro. Un percorso con caratteri strani diventa «?».
     *
     * @param  list<string>  $errors
     * @return list<string>
     */
    public static function summarize(array $errors): array
    {
        $out = [];
        foreach (array_slice($errors, 0, 30) as $error) {
            $at = strpos($error, ': ');
            $path = $at === false ? '' : substr($error, 0, $at);
            $kind = $at === false ? $error : substr($error, $at + 2);
            if (preg_match('/^[A-Za-z0-9_.\[\]-]{1,120}$/', $path) !== 1 || str_starts_with($kind, 'campo non previsto')) {
                $path = '?';
            }
            $out[] = $path.' → '.$kind;
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $current
     * @return array<mixed>
     */
    private static function pages(mixed $pages, array $current): array
    {
        if (! is_array($pages)) {
            return [];
        }
        $assets = self::assets($current);
        $out = [];
        $slugs = [];
        foreach (array_values($pages) as $page) {
            if (! is_array($page) || count($out) >= SpecValidator::MAX_PAGES) {
                continue;
            }
            $page = self::keep($page, ['slug', 'title', 'description', 'sections']);
            $slug = $page['slug'] ?? null;
            if (! is_string($slug) || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1 || strlen($slug) > 60 || in_array($slug, $slugs, true)) {
                continue;
            }
            $slugs[] = $slug;
            $page = self::set($page, 'title', self::text($page['title'] ?? null, 80));
            $page = self::set($page, 'description', self::text($page['description'] ?? null, 200));
            $old = self::byId($current, $slug);
            $sections = is_array($page['sections'] ?? null) ? array_values($page['sections']) : [];
            $clean = self::sections($sections, $old, $assets);
            // La trasparenza la scrive l'associazione: se l'AI l'ha omessa, resta dov'era (in fondo alla pagina).
            $present = array_column($clean, 'id');
            foreach ($old as $id => $before) {
                if (($before['type'] ?? null) === 'transparency' && ! in_array((string) $id, $present, true) && count($clean) < SpecValidator::MAX_SECTIONS) {
                    $clean[] = $before;
                }
            }
            $page['sections'] = $clean;
            $out[] = $page;
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $sections
     * @param  array<string, array<mixed>>  $old  le sezioni di prima di questa pagina, per identificativo
     * @param  list<string>  $assets
     * @return list<array<mixed>>
     */
    private static function sections(array $sections, array $old, array $assets): array
    {
        $out = [];
        $ids = [];
        foreach ($sections as $section) {
            if (! is_array($section) || count($out) >= SpecValidator::MAX_SECTIONS) {
                continue;
            }
            $section = self::keep($section, ['id', 'type', 'variant', 'locked', 'props']);
            $id = $section['id'] ?? null;
            if (! is_string($id) || preg_match('/^[a-z0-9-]{1,40}$/', $id) !== 1 || in_array($id, $ids, true)) {
                continue;
            }
            $type = is_string($section['type'] ?? null) ? SectionType::tryFrom($section['type']) : null;
            if ($type === null) {
                continue;
            }
            $before = $old[$id] ?? null;
            if ($type === SectionType::Transparency) {
                // La scrive l'associazione, non l'AI: resta quella di prima, se c'era.
                if ($before !== null && ($before['type'] ?? null) === 'transparency') {
                    $ids[] = $id;
                    $out[] = $before;
                }

                continue;
            }
            $ids[] = $id;
            $variant = $section['variant'] ?? 1;
            if (is_string($variant) && ctype_digit($variant)) {
                $variant = (int) $variant;
            }
            if (! is_int($variant) || $variant < 1 || $variant > $type->variants()) {
                $prev = $before['variant'] ?? 1;
                $variant = is_int($prev) && $prev >= 1 && $prev <= $type->variants() ? $prev : 1;
            }
            $section['variant'] = $variant;
            if (isset($section['locked']) && ! is_bool($section['locked'])) {
                unset($section['locked']);
            }
            $props = is_array($section['props'] ?? null) ? $section['props'] : [];
            $was = is_array($before['props'] ?? null) && ($before['type'] ?? null) === $type->value ? $before['props'] : [];
            $section['props'] = self::fields($type->fields(), $props, $was, $assets);
            $out[] = $section;
        }

        return $out;
    }

    /**
     * @param  array<string, Field>  $fields
     * @param  array<mixed>  $values
     * @param  array<mixed>  $was  i valori di prima (per rimettere le immagini)
     * @param  list<string>  $assets  le immagini caricate dal cliente, le sole ammesse
     * @return array<mixed>
     */
    private static function fields(array $fields, array $values, array $was, array $assets): array
    {
        $out = [];
        foreach ($fields as $name => $field) {
            $value = $values[$name] ?? null;
            $clean = match ($field->kind) {
                FieldKind::Text, FieldKind::Long => self::text($value, $field->max),
                FieldKind::Link => self::link($value),
                FieldKind::Image => self::image($value, $assets) ?? self::image($was[$name] ?? null, $assets),
                FieldKind::Flag => self::flag($value),
                FieldKind::Choice => self::choice($value, $field->options),
                FieldKind::Items => self::items($field, $value, $was[$name] ?? null, $assets),
            };
            if ($clean !== null) {
                $out[$name] = $clean;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $assets
     * @return list<array<mixed>>|null
     */
    private static function items(Field $field, mixed $value, mixed $was, array $assets): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $before = is_array($was) ? array_values($was) : [];
        $out = [];
        foreach (array_values($value) as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            $old = is_array($before[$i] ?? null) ? $before[$i] : [];
            $clean = self::fields($field->items, $item, $old, $assets);
            foreach ($field->items as $name => $sub) {
                if ($sub->required && ! isset($clean[$name])) {
                    continue 2;
                }
            }
            $out[] = $clean;
            if (count($out) >= $field->max) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $assets
     * @return array{asset: string, alt?: string}|null
     */
    private static function image(mixed $value, array $assets): ?array
    {
        if (! is_array($value) || ! is_string($value['asset'] ?? null) || ! in_array($value['asset'], $assets, true)) {
            return null;
        }
        $image = ['asset' => $value['asset']];
        $alt = self::text($value['alt'] ?? null, 200);
        if ($alt !== null) {
            $image['alt'] = $alt;
        }

        return $image;
    }

    /** @return array{label: string, link: string}|null */
    private static function action(mixed $action): ?array
    {
        if (! is_array($action)) {
            return null;
        }
        $label = self::text($action['label'] ?? null, 30);
        $link = self::link($action['link'] ?? null);

        return $label !== null && $link !== null ? ['label' => $label, 'link' => $link] : null;
    }

    private static function link(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return SpecValidator::validLink($value) ? $value : null;
    }

    private static function flag(mixed $value): ?bool
    {
        return match (true) {
            is_bool($value) => $value,
            $value === 'true', $value === 1 => true,
            $value === 'false', $value === 0 => false,
            default => null,
        };
    }

    /** @param  list<string>  $options */
    private static function choice(mixed $value, array $options): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && in_array($value, $options, true) ? $value : null;
    }

    /** Il testo senza caratteri di controllo, accorciato al massimo con «…» se serve; vuoto = assente. */
    private static function text(mixed $value, int $max): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (! is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_scrub($value)));
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            $value = rtrim(mb_substr($value, 0, max(1, $max - 1))).'…';
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $values
     * @param  list<string>  $allowed
     * @return array<mixed>
     */
    private static function keep(array $values, array $allowed): array
    {
        return array_intersect_key($values, array_flip($allowed));
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private static function set(array $values, string $key, mixed $value): array
    {
        if ($value === null) {
            unset($values[$key]);
        } else {
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * Le sezioni di una pagina della bozza di prima, per identificativo.
     *
     * @param  array<mixed>  $spec
     * @return array<string, array<mixed>>
     */
    private static function byId(array $spec, string $slug): array
    {
        $out = [];
        foreach (is_array($spec['pages'] ?? null) ? $spec['pages'] : [] as $page) {
            if (! is_array($page) || ($page['slug'] ?? null) !== $slug || ! is_array($page['sections'] ?? null)) {
                continue;
            }
            foreach ($page['sections'] as $section) {
                if (is_array($section) && is_string($section['id'] ?? null)) {
                    $out[$section['id']] = $section;
                }
            }
        }

        return $out;
    }

    /**
     * Gli identificativi delle immagini presenti nella bozza di prima: le sole che l'AI può riusare.
     *
     * @param  array<mixed>  $node
     * @return list<string>
     */
    private static function assets(array $node): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if ($key === 'asset' && is_string($value)) {
                $out[] = $value;
            } elseif (is_array($value)) {
                array_push($out, ...self::assets($value));
            }
        }

        return array_values(array_unique($out));
    }
}
