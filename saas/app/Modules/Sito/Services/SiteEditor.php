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
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\ProfileTemplates;
use App\Modules\Sito\Spec\SectionType;
use App\Modules\Sito\Spec\SpecValidator;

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
     * @return list<array{page: string, title: string, sections: list<array{id: string, type: string, label: string, locked: bool, fields: list<array{path: string, label: string, long: bool, value: string}>}>}>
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
                    'locked' => ($section['locked'] ?? false) === true, 'fields' => $fields,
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

        return new SiteContent($base->events, $base->courses, $this->entitlements->for($orgId)->has(Package::MemberArea) ? '/area' : null);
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
            SectionType::Join => 'Iscriviti', SectionType::Sponsors => 'Sponsor', SectionType::Cta => 'Invito',
        };
    }

    private function fieldLabel(string $name): string
    {
        return match ($name) {
            'title' => 'Titolo', 'subtitle' => 'Sottotitolo', 'body' => 'Testo', 'intro' => 'Introduzione', 'cta_label' => 'Testo del pulsante',
            'label' => 'Etichetta', 'text' => 'Testo', 'author' => 'Autore', 'question' => 'Domanda', 'answer' => 'Risposta', 'caption' => 'Didascalia',
            'hours' => 'Orari', 'value' => 'Numero', 'name' => 'Nome', 'address' => 'Indirizzo', 'capacity' => 'Capienza', 'description' => 'Descrizione',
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
