<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Sito\Contracts\SiteContent;
use App\Modules\Sito\Generator\SiteGenerator;
use App\Modules\Sito\Generator\SiteIdentity;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Spec\Field;
use App\Modules\Sito\Spec\FieldKind;
use App\Modules\Sito\Spec\Palette;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\SectionDefaults;
use App\Modules\Sito\Spec\ProfileTemplates;
use App\Modules\Sito\Spec\SectionType;
use App\Modules\Sito\Spec\SpecValidator;
use App\Modules\VitaAssociativa\Contracts\PublicLife;

/**
 * Lavorazione della bozza di un sito (saas/docs/SITI.md §2): testi modificati dal cliente, che diventano «bloccati» (le
 * rigenerazioni con l'AI non li toccano), e anteprima completa. Ogni modifica passa dal validatore: la bozza è sempre una
 * specifica valida.
 */
final readonly class SiteEditor
{
    public function __construct(
        private ActivityContent $activities,
        private OrgSettings $settings,
        private Entitlements $entitlements,
        private PublicLife $publicLife,
    ) {}

    /**
     * La bozza del sito; se non c'è ancora, parte dal profilo scelto.
     *
     * @return array<string, mixed>
     */
    public function draft(Site $site, string $orgName): array
    {
        $spec = $site->draft_spec;
        if ($spec === null) {
            $spec = ProfileTemplates::starter(Profile::from($site->profile), $orgName);
            $site->draft_spec = $spec;
            $site->save();
        }

        return $spec;
    }

    /**
     * I testi che il cliente può modificare, sezione per sezione, con il loro stato di blocco.
     *
     * @param  array<string, mixed>  $spec
     * @return list<array{page: string, title: string, sections: list<array{id: string, type: string, label: string, locked: bool, variant: int, variants: int, fields: list<array{path: string, label: string, long: bool, value: string}>}>}>
     */
    public function editable(array $spec): array
    {
        $out = [];
        foreach ($this->list($spec['pages'] ?? []) as $page) {
            $sections = [];
            foreach ($this->list($page['sections'] ?? []) as $section) {
                $type = SectionType::tryFrom(is_string($section['type'] ?? null) ? $section['type'] : '');
                if ($type === null) {
                    continue;
                }
                $props = is_array($section['props'] ?? null) ? $section['props'] : [];
                $fields = $this->textFields($type->fields(), $props, '');
                if ($fields === []) {
                    continue;
                }
                $sections[] = [
                    'id' => is_string($section['id'] ?? null) ? $section['id'] : '', 'type' => $type->value, 'label' => $this->label($type),
                    'locked' => ($section['locked'] ?? false) === true,
                    'variant' => is_int($section['variant'] ?? null) ? $section['variant'] : 1, 'variants' => $type->variants(), 'fields' => $fields,
                ];
            }
            $out[] = ['page' => is_string($page['slug'] ?? null) ? $page['slug'] : '', 'title' => is_string($page['title'] ?? null) ? $page['title'] : '', 'sections' => $sections];
        }

        return $out;
    }

    /**
     * Cambia un testo (percorso come «title» o «items.0.answer»): la sezione si blocca. Un percorso che non è un testo
     * della sezione, o un valore che rende la bozza non valida, è rifiutato.
     *
     * @throws SiteError
     */
    public function setText(Site $site, string $orgName, string $page, string $section, string $path, string $value): void
    {
        $spec = $this->draft($site, $orgName);
        $at = $this->locate($spec, $page, $section);
        $type = SectionType::tryFrom(is_string($at['sec']['type'] ?? null) ? $at['sec']['type'] : '');
        if ($type === null || ! $this->isTextPath($type->fields(), $path)) {
            throw new SiteError('Questo testo non si può modificare.');
        }
        $props = is_array($at['sec']['props'] ?? null) ? $at['sec']['props'] : [];
        $this->assign($props, explode('.', $path), $value);
        $sec = $at['sec'];
        $sec['props'] = $props;
        $sec['locked'] = true;
        $this->save($site, $this->replaceSection($spec, $at['p'], $at['s'], $sec));
    }

    /**
     * I posti dove va un'immagine (apertura, testo e immagine, elementi di una galleria...), con quella scelta ora.
     *
     * @param  array<string, mixed>  $spec
     * @return list<array{page: string, section: string, label: string, path: string, asset: string|null}>
     */
    public function imageSlots(array $spec): array
    {
        $out = [];
        foreach ($this->list($spec['pages'] ?? []) as $page) {
            foreach ($this->list($page['sections'] ?? []) as $section) {
                $type = SectionType::tryFrom(is_string($section['type'] ?? null) ? $section['type'] : '');
                $props = is_array($section['props'] ?? null) ? $section['props'] : [];
                if ($type === null) {
                    continue;
                }
                foreach ($this->imagePaths($type->fields(), $props, '') as $slot) {
                    $out[] = [
                        'page' => is_string($page['slug'] ?? null) ? $page['slug'] : '', 'section' => is_string($section['id'] ?? null) ? $section['id'] : '',
                        'label' => $this->label($type).($slot['path'] === 'image' ? '' : ' · '.$slot['path']), 'path' => $slot['path'], 'asset' => $slot['asset'],
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Mette (o toglie, con $asset nullo) un'immagine in un posto della sezione: la sezione si blocca.
     *
     * @throws SiteError
     */
    public function setImage(Site $site, string $orgName, string $page, string $section, string $path, ?string $asset, string $alt = '', bool $lock = true): void
    {
        $spec = $this->draft($site, $orgName);
        $at = $this->locate($spec, $page, $section);
        $type = SectionType::tryFrom(is_string($at['sec']['type'] ?? null) ? $at['sec']['type'] : '');
        if ($type === null || preg_match('/^(image|items\.\d{1,2}\.image)$/', $path) !== 1 || ! $this->isImagePath($type->fields(), $path)) {
            throw new SiteError('Qui non si può mettere un\'immagine.');
        }
        $props = is_array($at['sec']['props'] ?? null) ? $at['sec']['props'] : [];
        $parts = explode('.', $path);
        $value = $asset === null ? null : ['asset' => $asset, 'alt' => mb_substr(trim($alt), 0, 200)];
        if (count($parts) === 1) {
            $this->putImage($props, $parts[0], $value);
        } else {
            $items = is_array($props['items'] ?? null) ? $props['items'] : [];
            $i = (int) $parts[1];
            if (! isset($items[$i]) || ! is_array($items[$i])) {
                throw new SiteError('Posto non trovato.');
            }
            $this->putImage($items[$i], 'image', $value);
            $props['items'] = $items;
        }
        $sec = $at['sec'];
        $sec['props'] = $props;
        $sec['locked'] = $lock || ($sec['locked'] ?? false) === true;
        $this->save($site, $this->replaceSection($spec, $at['p'], $at['s'], $sec));
    }

    /**
     * Mette le immagini non ancora usate nei posti vuoti, nell'ordine in cui sono state caricate. Le sezioni non si bloccano:
     * l'AI può ancora riscriverne i testi. Restituisce quante ne ha messe.
     *
     * @param  list<array{id: string, alt: string}>  $assets  le immagini del sito, dalla più vecchia
     *
     * @throws SiteError
     */
    public function fillImageSlots(Site $site, string $orgName, array $assets): int
    {
        $slots = $this->imageSlots($this->draft($site, $orgName));
        $used = array_filter(array_column($slots, 'asset'));
        $free = array_values(array_filter($assets, static fn (array $a): bool => ! in_array($a['id'], $used, true)));
        $done = 0;
        foreach ($slots as $slot) {
            if ($slot['asset'] !== null || ! isset($free[$done])) {
                continue;
            }
            $this->setImage($site, $orgName, $slot['page'], $slot['section'], $slot['path'], $free[$done]['id'], $free[$done]['alt'], false);
            $done++;
        }

        return $done;
    }

    /**
     * @param  array<mixed>  $target
     * @param  array<string, mixed>|null  $value
     */
    private function putImage(array &$target, string $key, ?array $value): void
    {
        if ($value === null) {
            unset($target[$key]);
        } else {
            $target[$key] = $value;
        }
    }

    /** @param  array<string, Field>  $fields */
    private function isImagePath(array $fields, string $path): bool
    {
        $parts = explode('.', $path);
        if (count($parts) === 1) {
            return ($fields[$parts[0]] ?? null)?->kind === FieldKind::Image;
        }

        $items = $fields['items'] ?? null;

        return $items !== null && $items->kind === FieldKind::Items && ($items->items['image'] ?? null)?->kind === FieldKind::Image;
    }

    /**
     * @param  array<string, Field>  $fields
     * @param  array<mixed>  $props
     * @return list<array{path: string, asset: string|null}>
     */
    private function imagePaths(array $fields, array $props, string $prefix): array
    {
        $out = [];
        foreach ($fields as $name => $field) {
            $value = $props[$name] ?? null;
            if ($field->kind === FieldKind::Image) {
                $asset = is_array($value) && is_string($value['asset'] ?? null) ? $value['asset'] : null;
                $out[] = ['path' => $prefix.$name, 'asset' => $asset];
            } elseif ($field->kind === FieldKind::Items && is_array($value)) {
                foreach (array_values($value) as $i => $item) {
                    if (is_array($item)) {
                        array_push($out, ...$this->imagePaths($field->items, $item, $prefix.$name.'.'.$i.'.'));
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Scrive la sezione «Trasparenza» nella bozza: aggiorna quella che c'è, altrimenti la mette in una pagina sua. Con
     * $props nullo la toglie. La sezione resta bloccata, così l'AI non la riscrive.
     *
     * @param  array<string, mixed>|null  $props
     *
     * @throws SiteError
     */
    public function setTransparency(Site $site, string $orgName, ?array $props): void
    {
        $spec = $this->draft($site, $orgName);
        $section = ['id' => 'trasparenza', 'type' => SectionType::Transparency->value, 'variant' => 1, 'locked' => true, 'props' => $props];
        $pages = [];
        $found = false;
        foreach ($this->list($spec['pages'] ?? []) as $page) {
            $sections = [];
            foreach ($this->list($page['sections'] ?? []) as $current) {
                if (($current['type'] ?? null) !== SectionType::Transparency->value) {
                    $sections[] = $current;

                    continue;
                }
                if ($props !== null && ! $found) {
                    $sections[] = ['id' => $current['id'] ?? 'trasparenza'] + $section;
                    $found = true;
                }
            }
            // Una pagina che conteneva solo la Trasparenza se ne va con lei.
            if ($sections === []) {
                continue;
            }
            $page['sections'] = $sections;
            $pages[] = $page;
        }
        if ($props !== null && ! $found) {
            $slugs = array_column($pages, 'slug');
            $slug = 'trasparenza';
            for ($n = 2; in_array($slug, $slugs, true); $n++) {
                $slug = 'trasparenza-'.$n;
            }
            $pages[] = ['slug' => $slug, 'title' => 'Trasparenza', 'sections' => [$section]];
        }
        $spec['pages'] = $pages;
        $this->save($site, $spec);
    }

    public function hasWhatsapp(Site $site, string $orgName): bool
    {
        $data = $this->draft($site, $orgName)['site'] ?? null;

        return is_array($data) && ($data['whatsapp'] ?? false) === true;
    }

    /**
     * Sostituisce tutte le pagine della bozza (lo fa il percorso guidato quando si sceglie uno schema).
     *
     * @param  list<array<string, mixed>>  $pages
     *
     * @throws SiteError
     */
    public function replacePages(Site $site, string $orgName, array $pages): void
    {
        $spec = $this->draft($site, $orgName);
        $spec['pages'] = $pages;
        $this->save($site, $spec);
    }

    /**
     * I blocchi che si possono aggiungere a mano (quelli che non chiedono un'immagine: arrivano con i materiali).
     *
     * @return list<array{type: string, label: string}>
     */
    public function addable(): array
    {
        return array_map(fn (SectionType $t): array => ['type' => $t->value, 'label' => $this->label($t)], SectionDefaults::proposable());
    }

    /**
     * Aggiunge in fondo alla pagina un blocco con testi segnaposto.
     *
     * @throws SiteError
     */
    public function addSection(Site $site, string $orgName, string $page, string $type): void
    {
        $t = SectionType::tryFrom($type);
        if ($t === null || ! in_array($t, SectionDefaults::proposable(), true)) {
            throw new SiteError('Questo blocco non si può aggiungere.');
        }
        $spec = $this->draft($site, $orgName);
        $at = $this->pageAt($spec, $page);
        $sections = is_array($at['pg']['sections'] ?? null) ? array_values($at['pg']['sections']) : [];
        $taken = [];
        foreach ($sections as $s) {
            $taken[] = is_array($s) && is_string($s['id'] ?? null) ? $s['id'] : '';
        }
        $id = $t->value;
        for ($n = 2; in_array($id, $taken, true); $n++) {
            $id = $t->value.'-'.$n;
        }
        $sections[] = ['id' => $id, 'type' => $t->value, 'variant' => 1, 'props' => SectionDefaults::props($t, $orgName)];
        $this->save($site, $this->withSections($spec, $at['p'], $sections));
    }

    /** @throws SiteError */
    public function removeSection(Site $site, string $orgName, string $page, string $section): void
    {
        $spec = $this->draft($site, $orgName);
        $at = $this->locate($spec, $page, $section);
        $pg = $this->pageAt($spec, $page);
        $sections = is_array($pg['pg']['sections'] ?? null) ? $pg['pg']['sections'] : [];
        unset($sections[$at['s']]);
        if ($sections === []) {
            throw new SiteError('Una pagina deve avere almeno un blocco.');
        }
        $this->save($site, $this->withSections($spec, $pg['p'], array_values($sections)));
    }

    /** @throws SiteError */
    public function moveSection(Site $site, string $orgName, string $page, string $section, int $step): void
    {
        $spec = $this->draft($site, $orgName);
        $at = $this->locate($spec, $page, $section);
        $pg = $this->pageAt($spec, $page);
        $sections = is_array($pg['pg']['sections'] ?? null) ? array_values($pg['pg']['sections']) : [];
        $from = (int) $at['s'];
        $to = $from + ($step < 0 ? -1 : 1);
        if (! isset($sections[$to])) {
            return;
        }
        [$sections[$from], $sections[$to]] = [$sections[$to], $sections[$from]];
        $this->save($site, $this->withSections($spec, $pg['p'], $sections));
    }

    /** @throws SiteError */
    public function setVariant(Site $site, string $orgName, string $page, string $section, int $variant): void
    {
        $spec = $this->draft($site, $orgName);
        $at = $this->locate($spec, $page, $section);
        $sec = $at['sec'];
        $sec['variant'] = $variant;
        $this->save($site, $this->replaceSection($spec, $at['p'], $at['s'], $sec));
    }

    /** @throws SiteError */
    public function renamePage(Site $site, string $orgName, string $page, string $title): void
    {
        $title = trim(strip_tags($title));
        if ($title === '' || mb_strlen($title) > 60) {
            throw new SiteError('Il nome della pagina può avere da 1 a 60 caratteri.');
        }
        $spec = $this->draft($site, $orgName);
        $at = $this->pageAt($spec, $page);
        $pages = is_array($spec['pages'] ?? null) ? $spec['pages'] : [];
        $pg = $at['pg'];
        $pg['title'] = $title;
        $pages[$at['p']] = $pg;
        $spec['pages'] = $pages;
        $this->save($site, $spec);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{p: int|string, pg: array<mixed>}
     *
     * @throws SiteError
     */
    private function pageAt(array $spec, string $page): array
    {
        foreach (is_array($spec['pages'] ?? null) ? $spec['pages'] : [] as $p => $pg) {
            if (is_array($pg) && ($pg['slug'] ?? null) === $page) {
                return ['p' => $p, 'pg' => $pg];
            }
        }

        throw new SiteError('Pagina non trovata.');
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<mixed>  $sections
     * @return array<string, mixed>
     */
    private function withSections(array $spec, int|string $p, array $sections): array
    {
        $pages = is_array($spec['pages'] ?? null) ? $spec['pages'] : [];
        $pg = is_array($pages[$p] ?? null) ? $pages[$p] : [];
        $pg['sections'] = $sections;
        $pages[$p] = $pg;
        $spec['pages'] = $pages;

        return $spec;
    }

    public function typeLabel(string $type): string
    {
        $t = SectionType::tryFrom($type);

        return $t === null ? $type : $this->label($t);
    }

    /**
     * La palette e il colore del marchio scelti, con le palette tra cui scegliere (nome, colore principale).
     *
     * @return array{palette: string, primary: string|null, logo: string|null, palettes: list<array{value: string, label: string, color: string}>}
     */
    public function theme(Site $site, string $orgName): array
    {
        $theme = $this->draft($site, $orgName)['theme'] ?? null;
        $theme = is_array($theme) ? $theme : [];

        return [
            'palette' => is_string($theme['palette'] ?? null) ? $theme['palette'] : Palette::Mare->value,
            'primary' => is_string($theme['primary'] ?? null) ? $theme['primary'] : null,
            'logo' => $this->logoId($site, $orgName),
            'palettes' => array_map(static fn (Palette $p): array => ['value' => $p->value, 'label' => $p->label(), 'color' => $p->colors()['primary']], Palette::cases()),
        ];
    }

    /**
     * La palette del sito (i colori verificati). Il colore del marchio, se c'è, resta.
     *
     * @throws SiteError
     */
    public function setPalette(Site $site, string $orgName, string $palette): void
    {
        $choice = Palette::tryFrom($palette) ?? throw new SiteError('Palette non ammessa.');
        $spec = $this->draft($site, $orgName);
        $theme = is_array($spec['theme'] ?? null) ? $spec['theme'] : [];
        $theme['palette'] = $choice->value;
        $spec['theme'] = $theme;
        $this->save($site, $spec);
    }

    /**
     * Il colore principale del marchio, o null per tornare ai colori della palette.
     *
     * @return array{color: string, changed: bool}|null il colore salvato, e se è stato scurito per la leggibilità
     *
     * @throws SiteError
     */
    public function setBrandColor(Site $site, string $orgName, ?string $color): ?array
    {
        $spec = $this->draft($site, $orgName);
        $theme = is_array($spec['theme'] ?? null) ? $spec['theme'] : [];
        $result = null;
        if ($color === null || trim($color) === '') {
            unset($theme['primary']);
        } else {
            $result = Palette::brandPrimary($color) ?? throw new SiteError('Il colore non è valido: scrivilo come «#1f6b3a».');
            $theme['primary'] = $result['color'];
        }
        $spec['theme'] = $theme;
        $this->save($site, $spec);

        return $result;
    }

    public function logoId(Site $site, string $orgName): ?string
    {
        $data = $this->draft($site, $orgName)['site'] ?? null;
        $logo = is_array($data) ? ($data['logo'] ?? null) : null;

        return is_array($logo) && is_string($logo['asset'] ?? null) ? $logo['asset'] : null;
    }

    /** Il logo del sito (un'immagine già caricata), o null per toglierlo. */
    public function setLogo(Site $site, string $orgName, ?string $asset): void
    {
        $spec = $this->draft($site, $orgName);
        $data = is_array($spec['site'] ?? null) ? $spec['site'] : [];
        if ($asset === null) {
            unset($data['logo']);
        } else {
            $data['logo'] = ['asset' => $asset, 'alt' => ''];
        }
        $spec['site'] = $data;
        $this->save($site, $spec);
    }

    /** Pulsante WhatsApp fisso, acceso o spento (il numero è il telefono della segreteria). */
    public function setWhatsapp(Site $site, string $orgName, bool $on): void
    {
        $spec = $this->draft($site, $orgName);
        $data = is_array($spec['site'] ?? null) ? $spec['site'] : [];
        $data['whatsapp'] = $on;
        $spec['site'] = $data;
        $this->save($site, $spec);
    }

    /**
     * Sblocca una sezione (o la blocca): la prossima rigenerazione con l'AI potrà riscrivere solo le sbloccate.
     *
     * @throws SiteError
     */
    public function setLocked(Site $site, string $orgName, string $page, string $section, bool $locked): void
    {
        $spec = $this->draft($site, $orgName);
        $at = $this->locate($spec, $page, $section);
        $sec = $at['sec'];
        $sec['locked'] = $locked;
        $this->save($site, $this->replaceSection($spec, $at['p'], $at['s'], $sec));
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<mixed>  $sec
     * @return array<string, mixed>
     */
    private function replaceSection(array $spec, int|string $p, int|string $s, array $sec): array
    {
        $pages = is_array($spec['pages'] ?? null) ? $spec['pages'] : [];
        $pg = is_array($pages[$p] ?? null) ? $pages[$p] : [];
        $sections = is_array($pg['sections'] ?? null) ? $pg['sections'] : [];
        $sections[$s] = $sec;
        $pg['sections'] = $sections;
        $pages[$p] = $pg;
        $spec['pages'] = $pages;

        return $spec;
    }

    /**
     * @param  array<string, mixed>  $spec
     *
     * @throws SiteError
     */
    private function save(Site $site, array $spec): void
    {
        $errors = SpecValidator::validate($spec);
        if ($errors !== []) {
            throw new SiteError($errors[0]);
        }
        $site->draft_spec = $spec;
        $site->save();
    }

    /**
     * Dov'è una sezione nella specifica.
     *
     * @param  array<string, mixed>  $spec
     * @return array{p: int|string, s: int|string, sec: array<mixed>}
     *
     * @throws SiteError
     */
    private function locate(array $spec, string $page, string $section): array
    {
        $pages = is_array($spec['pages'] ?? null) ? $spec['pages'] : [];
        foreach ($pages as $p => $pg) {
            if (! is_array($pg) || ($pg['slug'] ?? null) !== $page) {
                continue;
            }
            $sections = is_array($pg['sections'] ?? null) ? $pg['sections'] : [];
            foreach ($sections as $s => $sec) {
                if (is_array($sec) && ($sec['id'] ?? null) === $section) {
                    return ['p' => $p, 's' => $s, 'sec' => $sec];
                }
            }
        }

        throw new SiteError('Sezione non trovata.');
    }

    /** I dati dell'ente che il sito mostra sempre (piè di pagina, contatti). */
    public function identity(string $orgName): SiteIdentity
    {
        $text = fn (string $k): ?string => is_string($v = $this->settings->get('ente.'.$k)) && trim($v) !== '' ? trim($v) : null;
        $place = trim(implode(' ', array_filter([$text('zip'), $text('city'), $text('province') !== null ? '('.$text('province').')' : null])));
        $address = trim(implode(', ', array_filter([$text('address'), $place !== '' ? $place : null])));

        return new SiteIdentity($orgName, $text('tax_code'), $text('vat'), $address !== '' ? $address : null, $text('email'), $text('phone'));
    }

    /** I contenuti vivi: eventi e corsi sul sito; l'area soci solo se l'associazione ha quell'add-on. */
    public function content(string $orgId): SiteContent
    {
        $base = $this->activities->forSite();

        return new SiteContent($base->events, $base->courses, $this->entitlements->for($orgId)->has(Package::MemberArea) ? '/area' : null, $this->publicLife->documents(), $this->publicLife->conventions());
    }

    /**
     * Una pagina dell'anteprima: HTML completo con gli stili dentro, così si vede senza pubblicare.
     *
     * @throws SiteError
     */
    public function preview(Site $site, string $orgId, string $orgName, string $page = 'home'): string
    {
        $files = (new SiteGenerator(static fn (string $id): string => '/gestionale/sito/'.$site->id.'/immagini/'.$id))->generate($this->draft($site, $orgName), $this->identity($orgName), $this->content($orgId));
        $path = $page === 'home' ? 'index.html' : $page.'/index.html';
        if (! isset($files[$path])) {
            throw new SiteError('Pagina non trovata.');
        }
        $css = '<style>'.$files['assets/theme.css'].$files['assets/site.css'].'</style>';
        $html = (string) preg_replace('#<link rel="stylesheet" href="[^"]*assets/theme\.css"><link rel="stylesheet" href="[^"]*assets/site\.css">#', '', $files[$path]);

        return str_replace('</head>', $css.'</head>', $html);
    }

    /**
     * @param  array<string, Field>  $fields
     * @param  array<mixed>  $props
     * @return list<array{path: string, label: string, long: bool, value: string}>
     */
    private function textFields(array $fields, array $props, string $prefix): array
    {
        $out = [];
        foreach ($fields as $name => $field) {
            $value = $props[$name] ?? null;
            if ($field->kind === FieldKind::Text || $field->kind === FieldKind::Long) {
                $out[] = ['path' => $prefix.$name, 'label' => $this->fieldLabel($name), 'long' => $field->kind === FieldKind::Long, 'value' => is_string($value) ? $value : ''];
            } elseif ($field->kind === FieldKind::Items && is_array($value)) {
                foreach (array_values($value) as $i => $item) {
                    if (is_array($item)) {
                        array_push($out, ...$this->textFields($field->items, $item, $prefix.$name.'.'.$i.'.'));
                    }
                }
            }
        }

        return $out;
    }

    /** @param  array<string, Field>  $fields */
    private function isTextPath(array $fields, string $path): bool
    {
        $parts = explode('.', $path);
        $name = array_shift($parts);
        $field = $fields[$name] ?? null;
        if ($field === null) {
            return false;
        }
        if ($parts === []) {
            return $field->kind === FieldKind::Text || $field->kind === FieldKind::Long;
        }

        return $field->kind === FieldKind::Items && count($parts) === 2 && ctype_digit($parts[0]) && $this->isTextPath($field->items, $parts[1]);
    }

    /**
     * @param  array<mixed>  $target
     * @param  list<string>  $path
     */
    private function assign(array &$target, array $path, string $value): void
    {
        $key = array_shift($path);
        $key = ctype_digit($key) ? (int) $key : $key;
        if ($path === []) {
            if (trim($value) === '') {
                unset($target[$key]);
            } else {
                $target[$key] = $value;
            }

            return;
        }
        if (! isset($target[$key]) || ! is_array($target[$key])) {
            throw new SiteError('Testo non trovato.');
        }
        $this->assign($target[$key], $path, $value);
    }

    private function label(SectionType $type): string
    {
        return match ($type) {
            SectionType::Hero => 'Apertura', SectionType::About => 'Chi siamo', SectionType::TextImage => 'Testo e immagine',
            SectionType::Numbers => 'Numeri', SectionType::Quote => 'Citazione', SectionType::Faq => 'Domande frequenti',
            SectionType::Gallery => 'Galleria', SectionType::Contact => 'Contatti', SectionType::Support => 'Sostienici',
            SectionType::Community => 'Comunità', SectionType::Events => 'Eventi', SectionType::Courses => 'Corsi',
            SectionType::Hours => 'Orari', SectionType::Places => 'Sedi e spazi', SectionType::Documents => 'Documenti',
            SectionType::Join => 'Iscriviti', SectionType::Sponsors => 'Sponsor', SectionType::Cta => 'Invito', SectionType::Transparency => 'Trasparenza',
        };
    }

    private function fieldLabel(string $name): string
    {
        return match ($name) {
            'title' => 'Titolo', 'subtitle' => 'Sottotitolo', 'body' => 'Testo', 'intro' => 'Introduzione', 'cta_label' => 'Testo del pulsante',
            'label' => 'Etichetta', 'text' => 'Testo', 'author' => 'Autore', 'question' => 'Domanda', 'answer' => 'Risposta', 'caption' => 'Didascalia',
            'hours' => 'Orari', 'value' => 'Numero', 'name' => 'Nome', 'address' => 'Indirizzo', 'capacity' => 'Capienza', 'description' => 'Descrizione', 'grantor' => 'Ente che ha erogato', 'amount' => 'Importo', 'date' => 'Data o periodo', 'purpose' => 'Causale',
            default => ucfirst(str_replace('_', ' ', $name)),
        };
    }

    /**
     * @return list<array<mixed>>
     */
    private function list(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }
}
