<?php

declare(strict_types=1);

namespace App\Modules\Sito\Generator;

use App\Modules\Sito\Consent\ConsentBundle;
use App\Modules\Sito\Contracts\PublicCourse;
use App\Modules\Sito\Contracts\PublicEvent;
use App\Modules\Sito\Contracts\SiteContent;
use App\Modules\Sito\Spec\FontSet;
use App\Modules\Sito\Spec\Palette;
use App\Modules\Sito\Spec\SectionType;
use App\Modules\Sito\Spec\SpecValidator;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Generatore deterministico: la specifica validata diventa HTML statico (saas/docs/SITI.md §1). Stessa specifica e
 * stessi dati = stessi byte. Ogni testo passa da htmlspecialchars; i collegamenti dalla lista ammessa del validatore.
 */
final class SiteGenerator
{
    /**
     * @param  (Closure(string): string)|null  $imageUrl  indirizzo di un'immagine caricata, dato il suo identificativo
     * @param  string|null  $baseUrl  indirizzo pubblico del sito (https://nome.dominio): se c'è, si aggiungono sitemap, canonical e anteprime social
     * @param  string|null  $reportUrl  pagina pubblica di segnalazione: se c'è, il piè di pagina ha il link «Segnala questo sito»
     * @param  bool  $stats  statistiche anonime accese: la pagina privacy lo dice
     */
    public function __construct(private readonly ?Closure $imageUrl = null, private readonly ?string $baseUrl = null, private readonly ?string $reportUrl = null, private readonly bool $stats = false, private readonly ConsentBundle $consent = new ConsentBundle) {}

    /**
     * @param  array<mixed>  $spec
     * @return array<string, string> percorso relativo => contenuto
     */
    public function generate(array $spec, SiteIdentity $identity, ?SiteContent $content = null): array
    {
        $content ??= new SiteContent;
        $errors = SpecValidator::validate($spec);
        if ($errors !== []) {
            throw new InvalidArgumentException('Specifica non valida: '.$errors[0]);
        }
        $palette = Palette::from(self::str(self::arr($spec, 'theme'), 'palette'));
        $font = FontSet::from(self::str(self::arr($spec, 'theme'), 'font'));
        $brand = self::str(self::arr($spec, 'theme'), 'primary');
        $pages = self::list($spec, 'pages');
        $site = self::arr($spec, 'site');
        $action = isset($spec['action']) && is_array($spec['action']) ? $spec['action'] : null;

        $nav = [];
        foreach ($pages as $page) {
            $nav[] = ['slug' => self::str($page, 'slug'), 'title' => self::str($page, 'title')];
        }
        // Le pagine degli elenchi pubblici ci sono solo se c'è qualcosa; una pagina del sito con lo stesso nome ha la precedenza.
        $lists = [];
        foreach (['eventi' => ['Calendario', self::calendarBody($content->events)], 'documenti' => ['Documenti', self::documentsBody($content->documents)], 'convenzioni' => ['Convenzioni', self::conventionsBody($content->conventions)]] as $slug => [$title, $body]) {
            if ($body !== '' && ! in_array($slug, array_column($nav, 'slug'), true)) {
                $lists[$slug] = [$title, $body];
                $nav[] = ['slug' => $slug, 'title' => $title];
            }
        }

        $files = [
            'assets/site.css' => SiteCss::base(),
            'assets/theme.css' => SiteCss::theme($palette, $font, $brand !== '' ? $brand : null),
        ];
        $mapSlug = self::contactSlug($pages);
        foreach ($pages as $page) {
            $slug = self::str($page, 'slug');
            $path = $slug === 'home' ? 'index.html' : $slug.'/index.html';
            $media = ($slug === $mapSlug ? $this->consent->mediaHtml('map') : '').($slug === 'home' ? $this->consent->mediaHtml('video') : '');
            $html = $this->page($page, $site, $action, $nav, $identity, $content);
            $files[$path] = $media === '' ? $html : str_replace('</main>', $media.'</main>', $html);
        }

        foreach ($content->events as $event) {
            $slug = 'eventi/'.self::slugFor($event->name, $event->id);
            $files[$slug.'/index.html'] = $this->eventPage($event, $site, $action, $nav, $identity, $content->booking[$event->id] ?? null);
            $files[$slug.'/evento.ics'] = EventIcs::from($event, $identity->name);
        }
        foreach ($content->courses as $course) {
            $files['corsi/'.self::slugFor($course->name, $course->id).'/index.html'] = $this->coursePage($course, $site, $action, $nav, $identity, $content->booking[$course->id] ?? null);
        }

        foreach ($lists as $slug => [$title, $body]) {
            $full = $title.' — '.self::str($site, 'name');
            $files[$slug.'/index.html'] = $this->shell($full, $full, '../', $slug, $body, $site, $action, $nav, $identity, $this->seo('/'.$slug, $full, $full));
        }

        // Privacy e note legali: sempre presenti, compilate con i dati dell'ente (saas/docs/SITI.md §5).
        $files['privacy/index.html'] = $this->privacyPage($site, $action, $nav, $identity, $content->booking !== []);
        if (! $this->consent->isEmpty()) {
            $files += $this->consent->files();
            $files['cookie/index.html'] = $this->shell('Cookie e servizi — '.self::str($site, 'name'), 'Cookie e servizi di altri usati dal sito.', '../', 'cookie', $this->consent->cookiePageHtml(), $site, $action, $nav, $identity, $this->seo('/cookie', 'Cookie e servizi — '.self::str($site, 'name'), 'Cookie e servizi di altri usati dal sito.'));
        }
        if ($this->baseUrl !== null) {
            $files['sitemap.xml'] = $this->sitemap(array_keys($files));
        }

        return $files;
    }

    /** @param  list<array{id: string, title: string, category: string, date: string|null, description: string, extension: string, size: int}>  $documents */
    private static function documentsBody(array $documents): string
    {
        if ($documents === []) {
            return '';
        }
        $groups = [];
        foreach ($documents as $d) {
            $meta = array_filter([$d['date'] !== null ? self::day($d['date']) : null, strtoupper($d['extension']).', '.max(1, (int) round($d['size'] / 1024)).' KB']);
            $groups[$d['category']][] = '<li><a href="/documenti/'.self::e($d['id']).'/file" rel="nofollow">'.self::e($d['title']).'</a> <span class="meta">('.self::e(implode(' · ', $meta)).')</span>'
                .($d['description'] !== '' ? '<br>'.self::e($d['description']) : '').'</li>';
        }
        $out = '';
        foreach ($groups as $category => $items) {
            $out .= ($category !== '' ? '<h2>'.self::e((string) $category).'</h2>' : '').'<ul>'.implode('', $items).'</ul>';
        }

        return '<section class="section"><div class="wrap"><h1>Documenti</h1>'.$out.'</div></section>';
    }

    /** @param  list<array{name: string, category: string, benefit: string, terms: string, address: string, phone: string, email: string, website: string, valid_to: string|null}>  $conventions */
    private static function conventionsBody(array $conventions): string
    {
        if ($conventions === []) {
            return '';
        }
        $out = '';
        foreach ($conventions as $c) {
            $contacts = array_filter([$c['address'], $c['phone'], $c['email']]);
            $web = preg_match('#^https?://#i', $c['website']) === 1 ? '<p><a href="'.self::e($c['website']).'" rel="noopener nofollow" target="_blank">Sito web</a></p>' : '';
            $out .= '<article><h2>'.self::e($c['name']).'</h2>'.($c['category'] !== '' ? '<p class="meta">'.self::e($c['category']).'</p>' : '')
                .'<p><strong>'.self::e($c['benefit']).'</strong></p>'.self::paragraphs($c['terms'])
                .($contacts !== [] ? '<p>'.self::e(implode(' · ', $contacts)).'</p>' : '').$web
                .($c['valid_to'] !== null ? '<p class="meta">Fino al '.self::e(self::day($c['valid_to'])).'</p>' : '').'</article>';
        }

        return '<section class="section"><div class="wrap"><h1>Convenzioni</h1><p>Sconti e vantaggi per i soci.</p>'.$out.'</div></section>';
    }

    private static function day(string $iso): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) === 1 ? $m[3].'/'.$m[2].'/'.$m[1] : $iso;
    }

    /** Mappa, calendario personale, condivisione e contatti: solo collegamenti, nessuno script e nulla di terzi nella pagina. */
    private function eventExtras(PublicEvent $e, SiteIdentity $identity): string
    {
        $links = ['<a href="/eventi/'.self::e(self::slugFor($e->name, $e->id)).'/evento.ics">Aggiungi al calendario</a>'];
        if ($e->place !== null && $e->place !== '') {
            $links[] = self::external('https://www.google.com/maps/search/?api=1&query='.rawurlencode($e->place), 'Apri la mappa');
        }
        $out = '<p class="links">'.implode(' · ', $links).'</p>';
        if ($this->baseUrl !== null) {
            $url = $this->baseUrl.'/eventi/'.self::slugFor($e->name, $e->id);
            $out .= '<p class="links">Condividi: '.implode(' · ', [
                self::external('https://wa.me/?text='.rawurlencode($e->name.' '.$url), 'WhatsApp'),
                self::external('https://www.facebook.com/sharer/sharer.php?u='.rawurlencode($url), 'Facebook'),
                '<a href="mailto:?subject='.rawurlencode($e->name).'&amp;body='.rawurlencode($url).'">Email</a>',
            ]).'</p>';
        }
        $contacts = [];
        if ($identity->email !== null && $identity->email !== '') {
            $contacts[] = '<a href="mailto:'.self::e($identity->email).'">'.self::e($identity->email).'</a>';
        }
        if ($identity->phone !== null && $identity->phone !== '') {
            $contacts[] = self::e($identity->phone);
        }

        return $contacts === [] ? $out : $out.'<p>Per informazioni: '.implode(' · ', $contacts).'</p>';
    }

    private static function external(string $url, string $label): string
    {
        return '<a href="'.self::e($url).'" target="_blank" rel="noopener noreferrer nofollow">'.self::e($label).'</a>';
    }

    /**
     * Gli eventi futuri mese per mese (arrivano già in ordine di data).
     *
     * @param  list<PublicEvent>  $events
     */
    private static function calendarBody(array $events): string
    {
        $names = ['Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'];
        $months = [];
        foreach ($events as $e) {
            $key = preg_match('/^(\d{4})-(\d{2})/', $e->startsAt, $m) === 1 ? ($names[(int) $m[2] - 1] ?? '').' '.$m[1] : '';
            $months[$key][] = '<li><a href="/eventi/'.self::e(self::slugFor($e->name, $e->id)).'">'.self::e($e->name).'</a> <span class="meta">'
                .self::e(self::when($e->startsAt)).($e->place !== null && $e->place !== '' ? ' · '.self::e($e->place) : '').'</span></li>';
        }
        $out = '';
        foreach ($months as $month => $items) {
            $out .= '<h2>'.self::e((string) $month).'</h2><ul>'.implode('', $items).'</ul>';
        }

        return $out === '' ? '' : '<section class="section"><div class="wrap"><h1>Calendario</h1>'.$out.'</div></section>';
    }

    /**
     * La pagina dove va la mappa: la prima con la sezione dei contatti, altrimenti la principale.
     *
     * @param  array<mixed>  $pages
     */
    private static function contactSlug(array $pages): string
    {
        foreach ($pages as $page) {
            $sections = is_array($page) && is_array($page['sections'] ?? null) ? $page['sections'] : [];
            foreach ($sections as $section) {
                if (is_array($section) && ($section['type'] ?? null) === SectionType::Contact->value) {
                    return self::str($page, 'slug');
                }
            }
        }

        return 'home';
    }

    /**
     * @param  list<string>  $paths  percorsi dei file generati
     */
    private function sitemap(array $paths): string
    {
        $urls = [];
        foreach ($paths as $path) {
            if (! str_ends_with($path, 'index.html')) {
                continue;
            }
            $dir = substr($path, 0, -strlen('index.html'));
            $urls[] = '<url><loc>'.self::e(rtrim((string) $this->baseUrl, '/').'/'.rtrim($dir, '/')).'</loc></url>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.implode('', $urls).'</urlset>'."\n";
    }

    /** Canonical e anteprime per i social, solo se si conosce l'indirizzo pubblico. */
    private function seo(string $path, string $title, string $description, string $type = 'website'): string
    {
        if ($this->baseUrl === null) {
            return '';
        }
        $url = self::e(rtrim($this->baseUrl, '/').$path);

        return '<link rel="canonical" href="'.$url.'"><meta property="og:type" content="'.$type.'"><meta property="og:title" content="'.self::e($title).'">'
            .'<meta property="og:description" content="'.self::e($description).'"><meta property="og:url" content="'.$url.'"><meta name="twitter:card" content="summary">';
    }

    /** Dati strutturati dell'associazione, sulla home. */
    private function organization(SiteIdentity $i): string
    {
        if ($this->baseUrl === null) {
            return '';
        }
        $data = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $i->name, 'url' => rtrim($this->baseUrl, '/').'/'];
        if ($i->email !== null && $i->email !== '') {
            $data['email'] = $i->email;
        }
        if ($i->phone !== null && $i->phone !== '') {
            $data['telephone'] = $i->phone;
        }
        if ($i->address !== null && $i->address !== '') {
            $data['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $i->address];
        }

        return self::jsonLd($data);
    }

    /**
     * @param  array<mixed>  $site
     * @param  array<mixed>|null  $action
     * @param  list<array{slug: string, title: string}>  $nav
     */
    private function privacyPage(array $site, ?array $action, array $nav, SiteIdentity $i, bool $booking = false): string
    {
        $contact = array_values(array_filter([$i->email !== null && $i->email !== '' ? 'email '.$i->email : null, $i->phone !== null && $i->phone !== '' ? 'telefono '.$i->phone : null]));
        $body = PrivacyText::body($i, $contact, $this->stats, $this->consent, $booking);

        return $this->shell('Privacy e note legali — '.self::str($site, 'name'), 'Informazioni sul trattamento dei dati e note legali.', '../', 'privacy', $body, $site, $action, $nav, $i, $this->seo('/privacy', 'Privacy e note legali — '.self::str($site, 'name'), 'Informazioni sul trattamento dei dati e note legali.'));
    }

    /**
     * @param  array<mixed>  $site
     * @param  array<mixed>|null  $action
     * @param  list<array{slug: string, title: string}>  $nav
     */
    private function eventPage(PublicEvent $e, array $site, ?array $action, array $nav, SiteIdentity $identity, ?string $booking = null): string
    {
        $body = '<article class="section"><div class="wrap"><h1>'.self::e($e->name).'</h1>'
            .'<p class="lead">'.self::e(self::when($e->startsAt)).($e->place !== null && $e->place !== '' ? ' · '.self::e($e->place) : '').'</p>'
            .'<p>'.self::e(self::price($e->feeCents)).($e->seatsFree !== null ? ' · '.self::e(self::seats($e->seatsFree)) : '').'</p>'
            .self::paragraphs($e->description)
            .($e->posterUrl !== null ? '<img src="'.self::e($e->posterUrl).'" alt="Locandina: '.self::e($e->name).'">' : '')
            .($booking !== null ? '<p><a class="btn" href="'.self::e($booking).'" rel="nofollow">Prenota (non soci)</a></p>' : '')
            .$this->eventExtras($e, $identity)
            .'</div></article>';
        $ld = [
            '@context' => 'https://schema.org', '@type' => 'Event', 'name' => $e->name, 'description' => $e->description,
            'startDate' => str_replace(' ', 'T', $e->startsAt),
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'organizer' => ['@type' => 'Organization', 'name' => $identity->name],
        ];
        if ($e->endsAt !== null) {
            $ld['endDate'] = str_replace(' ', 'T', $e->endsAt);
        }
        if ($e->place !== null && $e->place !== '') {
            $ld['location'] = ['@type' => 'Place', 'name' => $e->place];
        }

        return $this->shell($e->name.' — '.self::str($site, 'name'), $e->description !== '' ? $e->description : $e->name, '../../', '', $body, $site, $action, $nav, $identity, self::jsonLd($ld).$this->seo('/eventi/'.self::slugFor($e->name, $e->id), $e->name.' — '.self::str($site, 'name'), $e->description !== '' ? $e->description : $e->name, 'article'));
    }

    /**
     * @param  array<mixed>  $site
     * @param  array<mixed>|null  $action
     * @param  list<array{slug: string, title: string}>  $nav
     */
    private function coursePage(PublicCourse $c, array $site, ?array $action, array $nav, SiteIdentity $identity, ?string $booking = null): string
    {
        $body = '<article class="section"><div class="wrap"><h1>'.self::e($c->name).'</h1>'
            .'<p class="lead">'.self::e(self::schedule($c->schedule)).($c->place !== null && $c->place !== '' ? ' · '.self::e($c->place) : '').'</p>'
            .'<p>'.self::e(self::price($c->feeCents)).($c->seatsFree !== null ? ' · '.self::e(self::seats($c->seatsFree)) : '').'</p>'
            .self::paragraphs($c->description)
            .($c->posterUrl !== null ? '<img src="'.self::e($c->posterUrl).'" alt="Locandina: '.self::e($c->name).'">' : '')
            .($booking !== null ? '<p><a class="btn" href="'.self::e($booking).'" rel="nofollow">Iscriviti (non soci)</a></p>' : '')
            .'</div></article>';

        return $this->shell($c->name.' — '.self::str($site, 'name'), $c->description !== '' ? $c->description : $c->name, '../../', '', $body, $site, $action, $nav, $identity, $this->seo('/corsi/'.self::slugFor($c->name, $c->id), $c->name.' — '.self::str($site, 'name'), $c->description !== '' ? $c->description : $c->name, 'article'));
    }

    /**
     * @param  array<mixed>  $page
     * @param  array<mixed>  $site
     * @param  array<mixed>|null  $action
     * @param  list<array{slug: string, title: string}>  $nav
     */
    private function page(array $page, array $site, ?array $action, array $nav, SiteIdentity $identity, SiteContent $content): string
    {
        $slug = self::str($page, 'slug');
        $siteName = self::str($site, 'name');
        $title = self::str($page, 'title');
        $description = self::str($page, 'description') !== '' ? self::str($page, 'description') : self::str($site, 'tagline');
        $fullTitle = $slug === 'home' ? $siteName : "$title — $siteName";
        $body = '';
        foreach (self::list($page, 'sections') as $section) {
            $body .= $this->section($section, $content, $identity);
        }

        return $this->shell($fullTitle, $description, $slug === 'home' ? '' : '../', $slug, $body, $site, $action, $nav, $identity, $this->seo(self::pageHref($slug), $fullTitle, $description).($slug === 'home' ? $this->organization($identity) : ''));
    }

    /**
     * La cornice di ogni pagina: intestazione, menu, piè di pagina con i dati legali, pulsante d'azione fisso.
     *
     * @param  array<mixed>  $site
     * @param  array<mixed>|null  $action
     * @param  list<array{slug: string, title: string}>  $nav
     */
    private function shell(string $fullTitle, string $description, string $depth, string $currentSlug, string $body, array $site, ?array $action, array $nav, SiteIdentity $identity, string $head = ''): string
    {
        $siteName = self::str($site, 'name');
        $menu = '';
        foreach ($nav as $item) {
            $current = $item['slug'] === $currentSlug ? ' aria-current="page"' : '';
            $menu .= '<a href="'.self::e(self::pageHref($item['slug'])).'"'.$current.'>'.self::e($item['title']).'</a>';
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
            .($this->consent->isEmpty() ? '' : '<link rel="stylesheet" href="'.$depth.'assets/consenso.css"><script src="'.$depth.'assets/consenso.js" defer></script>')
            .$head
            .'</head><body><a class="skip" href="#contenuto">Vai al contenuto</a>'
            .'<header class="site-header"><div class="wrap"><a class="brand" href="/">'.$this->image($site, 'logo').self::e($siteName).'</a>'
            .'<nav class="nav" aria-label="Menu principale">'.$menu.'</nav></div></header>'
            .'<main id="contenuto">'.$body.'</main>'
            .$this->footer($identity).$actionHtml.self::whatsapp($site, $identity).'</body></html>'."\n";
    }

    /** @param  array<mixed>  $section */
    private function section(array $section, SiteContent $content, SiteIdentity $identity): string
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
            SectionType::Hours => $this->heading($props).'<dl class="hours">'.$this->each($props, static fn (array $i): string => '<dt>'
                .self::e(self::str($i, 'label')).'</dt><dd>'.self::e(self::str($i, 'hours')).'</dd>').'</dl>',
            SectionType::Places => $this->heading($props).self::paragraphs(self::str($props, 'body')).'<ul class="cards">'
                .$this->each($props, fn (array $i): string => '<li>'.$this->image($i, 'image', true).'<h3>'.self::e(self::str($i, 'name')).'</h3>'
                    .(self::str($i, 'address') !== '' ? '<p>'.self::e(self::str($i, 'address')).'</p>' : '')
                    .(self::str($i, 'capacity') !== '' ? '<p>Capienza: '.self::e(self::str($i, 'capacity')).'</p>' : '')
                    .self::paragraphs(self::str($i, 'description')).'</li>').'</ul>',
            SectionType::Documents => $this->heading($props).self::paragraphs(self::str($props, 'body')).'<ul class="docs">'
                .$this->each($props, static fn (array $i): string => '<li><a '.self::href(self::str($i, 'link')).'>'.self::e(self::str($i, 'title')).'</a>'
                    .(self::str($i, 'description') !== '' ? ' <span>'.self::e(self::str($i, 'description')).'</span>' : '').'</li>').'</ul>',
            SectionType::Join => $this->heading($props).self::paragraphs(self::str($props, 'body')).$this->join($props, $content, $identity),
            SectionType::Sponsors => $this->heading($props).'<ul class="sponsors">'.$this->each($props, fn (array $i): string => '<li>'
                .(self::str($i, 'link') !== '' ? '<a '.self::href(self::str($i, 'link')).'>' : '')
                .(isset($i['logo']) ? $this->image($i, 'logo', true) : self::e(self::str($i, 'name')))
                .(self::str($i, 'link') !== '' ? '</a>' : '').'</li>').'</ul>',
            SectionType::Events => $this->events($props, $variant, $content),
            SectionType::Courses => $this->courses($props, $content),
            SectionType::Transparency => $this->heading($props).self::paragraphs(self::str($props, 'body'))
                .'<ul class="docs">'.$this->each($props, static fn (array $i): string => '<li><strong>'.self::e(self::str($i, 'grantor')).'</strong>: '
                    .self::e(self::str($i, 'amount')).(self::str($i, 'date') !== '' ? ' — '.self::e(self::str($i, 'date')) : '')
                    .(self::str($i, 'purpose') !== '' ? ' <span>'.self::e(self::str($i, 'purpose')).'</span>' : '').'</li>').'</ul>',
            SectionType::Cta => $this->heading($props).self::paragraphs(self::str($props, 'body'))
                .'<p><a class="btn" '.self::href(self::str($props, 'link')).'>'.self::e(self::str($props, 'label')).'</a></p>',
        };

        return $open.$inner.'</div></section>';
    }

    /**
     * «Iscriviti»: con l'area soci porta lì; senza, diventa «chiedi informazioni» (email dell'ente, o un'àncora ai contatti).
     *
     * @param  array<mixed>  $props
     */
    private function join(array $props, SiteContent $content, SiteIdentity $identity): string
    {
        $label = self::str($props, 'label') !== '' ? self::str($props, 'label') : 'Iscriviti';
        if ($content->memberAreaUrl !== null) {
            return '<p><a class="btn" href="'.self::e($content->memberAreaUrl).'">'.self::e($label).'</a></p>';
        }
        if ($identity->email !== null && $identity->email !== '') {
            return '<p><a class="btn" href="mailto:'.self::e($identity->email).'">Chiedi informazioni</a></p>';
        }

        return '<p>Scrivici per avere informazioni su come iscriverti.</p>';
    }

    /**
     * Eventi del gestionale: schede (variante 1) o calendario in elenco (variante 2).
     *
     * @param  array<mixed>  $props
     */
    private function events(array $props, int $variant, SiteContent $content): string
    {
        $limit = (int) (self::str($props, 'limit') !== '' ? self::str($props, 'limit') : '6');
        $out = $this->heading($props).self::paragraphs(self::str($props, 'intro'));
        $events = array_slice($content->events, 0, $limit);
        if ($events === []) {
            return $out.'<p>Nessun evento in programma al momento.</p>';
        }
        $out .= '<ul class="cards v'.$variant.'">';
        foreach ($events as $e) {
            $out .= '<li>'.($variant === 1 && $e->posterUrl !== null ? '<img src="'.self::e($e->posterUrl).'" alt="Locandina: '.self::e($e->name).'" loading="lazy">' : '')
                .'<h3><a href="/eventi/'.self::e(self::slugFor($e->name, $e->id)).'">'.self::e($e->name).'</a></h3>'
                .'<p>'.self::e(self::when($e->startsAt)).($e->place !== null && $e->place !== '' ? ' · '.self::e($e->place) : '').'</p>'
                .'<p>'.self::e(self::price($e->feeCents)).'</p></li>';
        }

        return $out.'</ul>';
    }

    /**
     * Corsi del gestionale con i loro orari.
     *
     * @param  array<mixed>  $props
     */
    private function courses(array $props, SiteContent $content): string
    {
        $out = $this->heading($props).self::paragraphs(self::str($props, 'intro'));
        if ($content->courses === []) {
            return $out.'<p>I corsi saranno pubblicati a breve.</p>';
        }
        $out .= '<ul class="cards">';
        foreach ($content->courses as $c) {
            $out .= '<li><h3><a href="/corsi/'.self::e(self::slugFor($c->name, $c->id)).'">'.self::e($c->name).'</a></h3>'
                .'<p>'.self::e(self::schedule($c->schedule)).($c->place !== null && $c->place !== '' ? ' · '.self::e($c->place) : '').'</p>'
                .(($props['show_prices'] ?? false) === true ? '<p>'.self::e(self::price($c->feeCents)).'</p>' : '').'</li>';
        }

        return $out.'</ul>';
    }

    /** Indirizzo stabile di una pagina: il nome più le prime cifre dell'identificativo. */
    private static function slugFor(string $name, string $id): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(Str::ascii($name))), '-');

        return ($base !== '' ? substr($base, 0, 50).'-' : '').substr(str_replace('-', '', $id), 0, 8);
    }

    /** «5 dicembre 2026, ore 18:30» da «Y-m-d H:i». */
    private static function when(string $startsAt): string
    {
        $months = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/', $startsAt, $m) !== 1) {
            return $startsAt;
        }

        return ((int) $m[3]).' '.$months[((int) $m[2]) - 1].' '.$m[1].', ore '.$m[4];
    }

    private static function price(int $cents): string
    {
        return $cents === 0 ? 'Gratuito' : number_format($cents / 100, 2, ',', '.').' €';
    }

    private static function seats(int $free): string
    {
        return $free <= 0 ? 'Posti esauriti' : ($free === 1 ? '1 posto disponibile' : "$free posti disponibili");
    }

    /** @param  list<array{weekday: int, from: string, to: string}>  $schedule */
    private static function schedule(array $schedule): string
    {
        $days = [1 => 'Lunedì', 2 => 'Martedì', 3 => 'Mercoledì', 4 => 'Giovedì', 5 => 'Venerdì', 6 => 'Sabato', 7 => 'Domenica'];
        $parts = [];
        foreach ($schedule as $s) {
            $parts[] = ($days[$s['weekday']] ?? '').($s['from'] !== '' && $s['to'] !== '' ? ' '.$s['from'].'–'.$s['to'] : ($s['from'] !== '' ? ' dalle '.$s['from'] : ''));
        }

        return implode(', ', $parts);
    }

    /** @param  array<string, mixed>  $data */
    private static function jsonLd(array $data): string
    {
        return '<script type="application/ld+json">'.json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).'</script>';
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

    /**
     * Pulsante WhatsApp fisso verso la segreteria: un semplice collegamento (nessuno script, nulla parte finché non si tocca).
     *
     * @param  array<mixed>  $site
     */
    private static function whatsapp(array $site, SiteIdentity $identity): string
    {
        $number = ($site['whatsapp'] ?? false) === true ? WhatsappNumber::from($identity->phone) : null;
        if ($number === null) {
            return '';
        }

        return '<a class="wa-float" href="https://wa.me/'.$number.'?text='.rawurlencode('Ciao, vorrei informazioni su '.$identity->name)
            .'" target="_blank" rel="noopener noreferrer" aria-label="Scrivi alla segreteria su WhatsApp">Scrivici su WhatsApp</a>';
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

        $rows[] = '<p><a href="/privacy">Privacy e note legali</a></p>';
        if (! $this->consent->isEmpty()) {
            $rows[] = '<p><a href="/cookie">Cookie e servizi</a>'.($this->consent->needsBanner() ? ' · <button type="button" class="cs-link" data-consent-open>Gestisci cookie</button>' : '').'</p>';
        }
        if ($this->reportUrl !== null) {
            $rows[] = '<p><a href="'.self::e($this->reportUrl).'" rel="nofollow">Segnala questo sito</a></p>';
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
        return $slug === 'home' ? '/' : '/'.$slug;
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
