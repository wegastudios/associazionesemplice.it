<?php

declare(strict_types=1);

namespace App\Modules\Sito\Generator;

use App\Modules\Sito\Spec\FontSet;
use App\Modules\Sito\Spec\Palette;
use App\Modules\Sito\Spec\SectionType;
use App\Modules\Sito\Spec\SpecValidator;
use Closure;
use InvalidArgumentException;

/**
 * Generatore deterministico: la specifica validata diventa HTML statico (saas/docs/SITI.md §1). Stessa specifica e
 * stessi dati = stessi byte. Ogni testo passa da htmlspecialchars; i collegamenti dalla lista ammessa del validatore.
 */
final class SiteGenerator
{
    /** @param  (Closure(string): string)|null  $imageUrl  indirizzo di un'immagine caricata, dato il suo identificativo */
    public function __construct(private readonly ?Closure $imageUrl = null) {}

    /**
     * @param  array<mixed>  $spec
     * @return array<string, string> percorso relativo => contenuto
     */
    public function generate(array $spec, SiteIdentity $identity): array
    {
        $errors = SpecValidator::validate($spec);
        if ($errors !== []) {
            throw new InvalidArgumentException('Specifica non valida: '.$errors[0]);
        }
        $palette = Palette::from(self::str(self::arr($spec, 'theme'), 'palette'));
        $font = FontSet::from(self::str(self::arr($spec, 'theme'), 'font'));
        $pages = self::list($spec, 'pages');
        $site = self::arr($spec, 'site');
        $action = isset($spec['action']) && is_array($spec['action']) ? $spec['action'] : null;

        $nav = [];
        foreach ($pages as $page) {
            $nav[] = ['slug' => self::str($page, 'slug'), 'title' => self::str($page, 'title')];
        }

        $files = [
            'assets/site.css' => SiteCss::base(),
            'assets/theme.css' => SiteCss::theme($palette, $font),
        ];
        foreach ($pages as $page) {
            $slug = self::str($page, 'slug');
            $path = $slug === 'home' ? 'index.html' : $slug.'/index.html';
            $files[$path] = $this->page($page, $site, $action, $nav, $identity);
        }

        return $files;
    }

    /**
     * @param  array<mixed>  $page
     * @param  array<mixed>  $site
     * @param  array<mixed>|null  $action
     * @param  list<array{slug: string, title: string}>  $nav
     */
    private function page(array $page, array $site, ?array $action, array $nav, SiteIdentity $identity): string
    {
        $slug = self::str($page, 'slug');
        $siteName = self::str($site, 'name');
        $title = self::str($page, 'title');
        $description = self::str($page, 'description') !== '' ? self::str($page, 'description') : self::str($site, 'tagline');
        $fullTitle = $slug === 'home' ? $siteName : "$title — $siteName";
        $depth = $slug === 'home' ? '' : '../';

        $menu = '';
        foreach ($nav as $item) {
            $current = $item['slug'] === $slug ? ' aria-current="page"' : '';
            $menu .= '<a href="'.self::e(self::pageHref($item['slug'])).'"'.$current.'>'.self::e($item['title']).'</a>';
        }

        $body = '';
        foreach (self::list($page, 'sections') as $section) {
            $body .= $this->section($section);
        }

        $actionHtml = '';
        if ($action !== null) {
            $actionHtml = '<a class="btn fixed-action" '.self::href(self::str($action, 'link')).'>'.self::e(self::str($action, 'label')).'</a>';
        }

        return '<!doctype html><html lang="it"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.self::e($fullTitle).'</title>'
            .'<meta name="description" content="'.self::e($description).'">'
            .'<link rel="stylesheet" href="'.$depth.'assets/theme.css"><link rel="stylesheet" href="'.$depth.'assets/site.css">'
            .'</head><body><a class="skip" href="#contenuto">Vai al contenuto</a>'
            .'<header class="site-header"><div class="wrap"><a class="brand" href="/">'.self::e($siteName).'</a>'
            .'<nav class="nav" aria-label="Menu principale">'.$menu.'</nav></div></header>'
            .'<main id="contenuto">'.$body.'</main>'
            .$this->footer($identity).$actionHtml.'</body></html>'."\n";
    }

    /** @param  array<mixed>  $section */
    private function section(array $section): string
    {
        $type = SectionType::from(self::str($section, 'type'));
        $variant = isset($section['variant']) && is_int($section['variant']) ? $section['variant'] : 1;
        $props = self::arr($section, 'props');
        $id = self::e(self::str($section, 'id'));
        $open = '<section class="section '.$type->value.' v'.$variant.'" id="'.$id.'"><div class="wrap">';

        $inner = match ($type) {
            SectionType::Hero => $this->hero($props),
            SectionType::About => $this->heading($props).self::paragraphs(self::str($props, 'body')).$this->image($props, 'image'),
            SectionType::TextImage => '<div class="cols v'.$variant.'"><div>'.$this->heading($props).self::paragraphs(self::str($props, 'body'))
                .'</div><div class="media">'.$this->image($props, 'image').'</div></div>',
            SectionType::Numbers => $this->heading($props).'<div class="numbers">'.$this->each($props, static fn (array $i): string => '<div><strong>'
                .self::e(self::str($i, 'value')).'</strong>'.self::e(self::str($i, 'label')).'</div>').'</div>',
            SectionType::Quote => '<blockquote class="quote">'.self::paragraphs(self::str($props, 'text'))
                .(self::str($props, 'author') !== '' ? '<cite>'.self::e(self::str($props, 'author')).'</cite>' : '').'</blockquote>',
            SectionType::Faq => $this->heading($props).$this->each($props, static fn (array $i): string => '<details><summary>'
                .self::e(self::str($i, 'question')).'</summary>'.self::paragraphs(self::str($i, 'answer')).'</details>'),
            SectionType::Gallery => $this->heading($props).'<ul class="gallery">'.$this->each($props, fn (array $i): string => '<li><figure>'
                .$this->image($i, 'image', true).(self::str($i, 'caption') !== '' ? '<figcaption>'.self::e(self::str($i, 'caption')).'</figcaption>' : '')
                .'</figure></li>').'</ul>',
            SectionType::Contact => $this->heading($props).self::paragraphs(self::str($props, 'body'))
                .(self::str($props, 'hours') !== '' ? '<p><strong>Orari:</strong> '.self::e(self::str($props, 'hours')).'</p>' : ''),
            SectionType::Support => $this->heading($props).self::paragraphs(self::str($props, 'body'))
                .(($props['five_per_thousand'] ?? false) === true ? '<p>Puoi destinare il tuo 5×1000 a questa associazione: nella dichiarazione dei redditi indica il codice fiscale che trovi in fondo alla pagina.</p>' : '')
                .(self::str($props, 'donate_link') !== '' ? '<p><a class="btn" '.self::href(self::str($props, 'donate_link')).'>Sostienici</a></p>' : ''),
            SectionType::Community => $this->heading($props).self::paragraphs(self::str($props, 'body'))
                .'<ul class="links">'.$this->each($props, fn (array $i): string => '<li><a class="btn" '.self::href(self::str($i, 'link')).'>'
                    .self::e(self::str($i, 'label')).'</a></li>').'</ul>',
            SectionType::Cta => $this->heading($props).self::paragraphs(self::str($props, 'body'))
                .'<p><a class="btn" '.self::href(self::str($props, 'link')).'>'.self::e(self::str($props, 'label')).'</a></p>',
        };

        return $open.$inner.'</div></section>';
    }

    /** @param  array<mixed>  $props */
    private function hero(array $props): string
    {
        return '<h1>'.self::e(self::str($props, 'title')).'</h1>'
            .(self::str($props, 'subtitle') !== '' ? '<p class="lead">'.self::e(self::str($props, 'subtitle')).'</p>' : '')
            .(self::str($props, 'cta_label') !== '' && self::str($props, 'cta_link') !== ''
                ? '<p><a class="btn" '.self::href(self::str($props, 'cta_link')).'>'.self::e(self::str($props, 'cta_label')).'</a></p>' : '')
            .$this->image($props, 'image');
    }

    /** @param  array<mixed>  $props */
    private function heading(array $props): string
    {
        return self::str($props, 'title') !== '' ? '<h2>'.self::e(self::str($props, 'title')).'</h2>' : '';
    }

    /** @param  array<mixed>  $props */
    private function image(array $props, string $key, bool $lazy = false): string
    {
        $image = $props[$key] ?? null;
        if (! is_array($image)) {
            return '';
        }
        $asset = self::str($image, 'asset');
        $url = $this->imageUrl !== null ? ($this->imageUrl)($asset) : '/media/'.$asset.'.webp';

        return '<img src="'.self::e($url).'" alt="'.self::e(self::str($image, 'alt')).'"'.($lazy ? ' loading="lazy"' : '').'>';
    }

    /**
     * @param  array<mixed>  $props
     * @param  Closure(array<mixed>): string  $render
     */
    private function each(array $props, Closure $render): string
    {
        $out = '';
        foreach (self::list($props, 'items') as $item) {
            $out .= $render($item);
        }

        return $out;
    }

    private function footer(SiteIdentity $i): string
    {
        $rows = ['<p><strong>'.self::e($i->name).'</strong></p>'];
        if ($i->address !== null && $i->address !== '') {
            $rows[] = '<p>'.self::e($i->address).'</p>';
        }
        if ($i->taxCode !== null && $i->taxCode !== '') {
            $rows[] = '<p>Codice fiscale: '.self::e($i->taxCode).'</p>';
        }
        if ($i->vatNumber !== null && $i->vatNumber !== '') {
            $rows[] = '<p>Partita IVA: '.self::e($i->vatNumber).'</p>';
        }
        if ($i->email !== null && $i->email !== '') {
            $rows[] = '<p><a href="mailto:'.self::e($i->email).'">'.self::e($i->email).'</a></p>';
        }
        if ($i->phone !== null && $i->phone !== '') {
            $rows[] = '<p>Tel. '.self::e($i->phone).'</p>';
        }

        return '<footer class="site-footer"><div class="wrap">'.implode('', $rows).'</div></footer>';
    }

    /** Collegamento ammesso → attributi href (e rel per gli indirizzi esterni). */
    private static function href(string $link): string
    {
        if (str_starts_with($link, 'pagina:')) {
            return 'href="'.self::e(self::pageHref(substr($link, 7))).'"';
        }

        return 'href="'.self::e($link).'"'.(str_starts_with($link, 'https://') ? ' rel="noopener noreferrer"' : '');
    }

    private static function pageHref(string $slug): string
    {
        return $slug === 'home' ? '/' : '/'.$slug.'/';
    }

    private static function paragraphs(string $text): string
    {
        $out = '';
        foreach (preg_split('/\R{2,}/', trim($text)) ?: [] as $p) {
            if (trim($p) !== '') {
                $out .= '<p>'.nl2br(self::e(trim($p)), false).'</p>';
            }
        }

        return $out;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param  array<mixed>  $a
     * @return array<mixed>
     */
    private static function arr(array $a, string $key): array
    {
        return isset($a[$key]) && is_array($a[$key]) ? $a[$key] : [];
    }

    /**
     * @param  array<mixed>  $a
     * @return list<array<mixed>>
     */
    private static function list(array $a, string $key): array
    {
        $out = [];
        foreach (self::arr($a, $key) as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @param  array<mixed>  $a */
    private static function str(array $a, string $key): string
    {
        return isset($a[$key]) && is_string($a[$key]) ? $a[$key] : '';
    }
}
