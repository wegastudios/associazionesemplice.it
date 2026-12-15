<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/**
 * Controllo rigido della specifica del sito (saas/docs/SITI.md §1, §7): vale per ciò che produce l'AI e per ogni
 * modifica del cliente. Restituisce l'elenco degli errori, ciascuno con il suo percorso; vuoto = specifica valida.
 */
final class SpecValidator
{
    public const VERSION = 1;

    public const MAX_PAGES = 30;

    public const MAX_SECTIONS = 25;

    private const SLUG = '/^[a-z0-9]+(-[a-z0-9]+)*$/';

    private const ID = '/^[a-z0-9-]{1,40}$/';

    private const ASSET = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** @return list<string> */
    public static function validate(mixed $spec): array
    {
        if (! is_array($spec)) {
            return ['La specifica deve essere un oggetto.'];
        }
        $errors = [];
        self::onlyKeys($spec, ['version', 'profile', 'theme', 'site', 'action', 'pages'], '', $errors);
        if (($spec['version'] ?? null) !== self::VERSION) {
            $errors[] = 'version: versione non supportata.';
        }
        if (! is_string($spec['profile'] ?? null) || Profile::tryFrom($spec['profile']) === null) {
            $errors[] = 'profile: profilo non valido.';
        }
        self::theme($spec['theme'] ?? null, $errors);
        self::site($spec['site'] ?? null, $errors);
        if (isset($spec['action'])) {
            self::action($spec['action'], $errors);
        }
        self::pages($spec['pages'] ?? null, $errors);

        return $errors;
    }

    /** Un indirizzo ammesso: https, mailto, tel, una pagina del sito («pagina:slug») o un'àncora («#id»). */
    public static function validLink(string $link): bool
    {
        if ($link === '' || mb_strlen($link) > 500 || preg_match('/[\x00-\x20"<>\\\\]/', $link) === 1) {
            return false;
        }
        if (str_starts_with($link, 'https://')) {
            return filter_var($link, FILTER_VALIDATE_URL) !== false && is_string(parse_url($link, PHP_URL_HOST));
        }
        if (str_starts_with($link, 'mailto:')) {
            return filter_var(substr($link, 7), FILTER_VALIDATE_EMAIL) !== false;
        }
        if (str_starts_with($link, 'tel:')) {
            return preg_match('/^\+?[0-9]{5,15}$/', substr($link, 4)) === 1;
        }
        if (str_starts_with($link, 'pagina:')) {
            return preg_match(self::SLUG, substr($link, 7)) === 1;
        }

        return preg_match('/^#[a-z0-9-]{1,40}$/', $link) === 1;
    }

    /** @param  list<string>  $errors */
    private static function theme(mixed $theme, array &$errors): void
    {
        if (! is_array($theme)) {
            $errors[] = 'theme: obbligatorio.';

            return;
        }
        self::onlyKeys($theme, ['palette', 'font', 'primary'], 'theme', $errors);
        if (array_key_exists('primary', $theme) && (! is_string($theme['primary']) || preg_match('/^#[0-9a-f]{6}$/', $theme['primary']) !== 1 || ! Palette::readable($theme['primary']))) {
            $errors[] = 'theme.primary: colore non ammesso (serve «#rrggbb» abbastanza scuro da leggere il testo).';
        }
        if (! is_string($theme['palette'] ?? null) || Palette::tryFrom($theme['palette']) === null) {
            $errors[] = 'theme.palette: palette non ammessa.';
        }
        if (! is_string($theme['font'] ?? null) || FontSet::tryFrom($theme['font']) === null) {
            $errors[] = 'theme.font: caratteri non ammessi.';
        }
    }

    /** @param  list<string>  $errors */
    private static function site(mixed $site, array &$errors): void
    {
        if (! is_array($site)) {
            $errors[] = 'site: obbligatorio.';

            return;
        }
        self::onlyKeys($site, ['name', 'tagline', 'whatsapp', 'logo'], 'site', $errors);
        if (array_key_exists('logo', $site)) {
            self::image($site['logo'], 'site.logo', $errors);
        }
        if (array_key_exists('whatsapp', $site) && ! is_bool($site['whatsapp'])) {
            $errors[] = 'site.whatsapp: sì o no.';
        }
        self::text($site['name'] ?? null, 120, true, 'site.name', $errors);
        self::text($site['tagline'] ?? null, 160, false, 'site.tagline', $errors);
    }

    /** @param  list<string>  $errors */
    private static function action(mixed $action, array &$errors): void
    {
        if (! is_array($action)) {
            $errors[] = 'action: deve essere un oggetto.';

            return;
        }
        self::onlyKeys($action, ['label', 'link'], 'action', $errors);
        self::text($action['label'] ?? null, 30, true, 'action.label', $errors);
        self::link($action['link'] ?? null, true, 'action.link', $errors);
    }

    /** @param  list<string>  $errors */
    private static function pages(mixed $pages, array &$errors): void
    {
        if (! is_array($pages) || ! array_is_list($pages) || $pages === []) {
            $errors[] = 'pages: serve almeno una pagina.';

            return;
        }
        if (count($pages) > self::MAX_PAGES) {
            $errors[] = 'pages: al massimo '.self::MAX_PAGES.' pagine.';

            return;
        }
        $slugs = [];
        foreach ($pages as $i => $page) {
            $path = "pages[$i]";
            if (! is_array($page)) {
                $errors[] = "$path: deve essere un oggetto.";

                continue;
            }
            self::onlyKeys($page, ['slug', 'title', 'description', 'sections'], $path, $errors);
            $slug = $page['slug'] ?? null;
            if (! is_string($slug) || preg_match(self::SLUG, $slug) !== 1 || strlen($slug) > 60) {
                $errors[] = "$path.slug: indirizzo di pagina non valido.";
            } elseif (in_array($slug, $slugs, true)) {
                $errors[] = "$path.slug: indirizzo già usato.";
            } else {
                $slugs[] = $slug;
            }
            self::text($page['title'] ?? null, 80, true, "$path.title", $errors);
            self::text($page['description'] ?? null, 200, false, "$path.description", $errors);
            self::sections($page['sections'] ?? null, $path, $errors);
        }
        if (! in_array('home', $slugs, true)) {
            $errors[] = 'pages: manca la pagina «home».';
        }
    }

    /** @param  list<string>  $errors */
    private static function sections(mixed $sections, string $path, array &$errors): void
    {
        if (! is_array($sections) || ! array_is_list($sections) || $sections === []) {
            $errors[] = "$path.sections: serve almeno una sezione.";

            return;
        }
        if (count($sections) > self::MAX_SECTIONS) {
            $errors[] = "$path.sections: al massimo ".self::MAX_SECTIONS.' sezioni.';

            return;
        }
        $ids = [];
        foreach ($sections as $i => $section) {
            $p = "$path.sections[$i]";
            if (! is_array($section)) {
                $errors[] = "$p: deve essere un oggetto.";

                continue;
            }
            self::onlyKeys($section, ['id', 'type', 'variant', 'locked', 'props'], $p, $errors);
            $id = $section['id'] ?? null;
            if (! is_string($id) || preg_match(self::ID, $id) !== 1) {
                $errors[] = "$p.id: identificativo non valido.";
            } elseif (in_array($id, $ids, true)) {
                $errors[] = "$p.id: identificativo già usato nella pagina.";
            } else {
                $ids[] = $id;
            }
            $type = is_string($section['type'] ?? null) ? SectionType::tryFrom($section['type']) : null;
            if ($type === null) {
                $errors[] = "$p.type: sezione non presente nel catalogo.";

                continue;
            }
            $variant = $section['variant'] ?? 1;
            if (! is_int($variant) || $variant < 1 || $variant > $type->variants()) {
                $errors[] = "$p.variant: variante non valida.";
            }
            if (isset($section['locked']) && ! is_bool($section['locked'])) {
                $errors[] = "$p.locked: deve essere vero o falso.";
            }
            $props = $section['props'] ?? [];
            if (! is_array($props)) {
                $errors[] = "$p.props: deve essere un oggetto.";

                continue;
            }
            self::fields($type->fields(), $props, "$p.props", $errors);
        }
    }

    /**
     * @param  array<string, Field>  $fields
     * @param  array<mixed>  $values
     * @param  list<string>  $errors
     */
    private static function fields(array $fields, array $values, string $path, array &$errors): void
    {
        self::onlyKeys($values, array_keys($fields), $path, $errors);
        foreach ($fields as $name => $field) {
            $value = $values[$name] ?? null;
            $p = "$path.$name";
            if ($value === null || $value === '') {
                if ($field->required) {
                    $errors[] = "$p: obbligatorio.";
                }

                continue;
            }
            switch ($field->kind) {
                case FieldKind::Text:
                case FieldKind::Long:
                    self::text($value, $field->max, true, $p, $errors);
                    break;
                case FieldKind::Link:
                    self::link($value, true, $p, $errors);
                    break;
                case FieldKind::Image:
                    self::image($value, $p, $errors);
                    break;
                case FieldKind::Flag:
                    if (! is_bool($value)) {
                        $errors[] = "$p: deve essere vero o falso.";
                    }
                    break;
                case FieldKind::Choice:
                    if (! is_string($value) || ! in_array($value, $field->options, true)) {
                        $errors[] = "$p: valore non ammesso.";
                    }
                    break;
                case FieldKind::Items:
                    self::items($field, $value, $p, $errors);
                    break;
            }
        }
    }

    /** @param  list<string>  $errors */
    private static function items(Field $field, mixed $value, string $path, array &$errors): void
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[] = "$path: deve essere un elenco.";

            return;
        }
        if (count($value) > $field->max) {
            $errors[] = "$path: al massimo {$field->max} elementi.";

            return;
        }
        if ($value === [] && $field->required) {
            $errors[] = "$path: serve almeno un elemento.";
        }
        foreach ($value as $i => $item) {
            if (! is_array($item)) {
                $errors[] = "{$path}[$i]: deve essere un oggetto.";

                continue;
            }
            self::fields($field->items, $item, "{$path}[$i]", $errors);
        }
    }

    /** @param  list<string>  $errors */
    private static function image(mixed $value, string $path, array &$errors): void
    {
        if (! is_array($value)) {
            $errors[] = "$path: immagine non valida.";

            return;
        }
        self::onlyKeys($value, ['asset', 'alt'], $path, $errors);
        if (! is_string($value['asset'] ?? null) || preg_match(self::ASSET, $value['asset']) !== 1) {
            $errors[] = "$path.asset: l'immagine deve essere una di quelle caricate.";
        }
        self::text($value['alt'] ?? null, 200, false, "$path.alt", $errors);
    }

    /** @param  list<string>  $errors */
    private static function link(mixed $value, bool $required, string $path, array &$errors): void
    {
        if ($value === null || $value === '') {
            if ($required) {
                $errors[] = "$path: obbligatorio.";
            }

            return;
        }
        if (! is_string($value) || ! self::validLink($value)) {
            $errors[] = "$path: indirizzo non ammesso (solo https, mailto, tel, pagine del sito).";
        }
    }

    /** @param  list<string>  $errors */
    private static function text(mixed $value, int $max, bool $required, string $path, array &$errors): void
    {
        if ($value === null || $value === '') {
            if ($required) {
                $errors[] = "$path: obbligatorio.";
            }

            return;
        }
        if (! is_string($value)) {
            $errors[] = "$path: deve essere un testo.";

            return;
        }
        if (mb_strlen($value) > $max) {
            $errors[] = "$path: troppo lungo (massimo $max caratteri).";
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1 || ! mb_check_encoding($value, 'UTF-8')) {
            $errors[] = "$path: contiene caratteri non ammessi.";
        }
    }

    /**
     * @param  array<mixed>  $values
     * @param  list<int|string>  $allowed
     * @param  list<string>  $errors
     */
    private static function onlyKeys(array $values, array $allowed, string $path, array &$errors): void
    {
        foreach (array_keys($values) as $key) {
            if (! in_array($key, $allowed, true)) {
                $errors[] = ($path === '' ? '' : "$path.").$key.': campo non previsto.';
            }
        }
    }
}
