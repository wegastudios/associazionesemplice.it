<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Contracts\SiteWriter;
use App\Modules\Sito\Contracts\WriterRequest;
use App\Modules\Sito\Spec\ProfileTemplates;
use App\Modules\Sito\Spec\SectionType;

/**
 * Scrittore di prova: nessuna chiamata esterna. Parte dal modello del profilo (o dalla bozza ricevuta), applica lo slogan del
 * questionario e riempie i segnaposto dello schema scelto («Titolo da scrivere», «Da scrivere») con testi d'esempio per tipo
 * di blocco. È ciò che si vede nella demo, dove non c'è un fornitore AI: i testi sono d'esempio, non scritti dall'AI.
 */
final readonly class FakeSiteWriter implements SiteWriter
{
    private const PLACEHOLDERS = ['Titolo da scrivere', 'Da scrivere', 'Qui scriveremo il testo di questa sezione.'];

    public function write(WriterRequest $request): array
    {
        $spec = $request->current ?? ProfileTemplates::starter($request->profile, $request->orgName);
        $slogan = trim($request->brief['slogan'] ?? '');
        if ($slogan !== '') {
            $site = is_array($spec['site'] ?? null) ? $spec['site'] : [];
            $site['tagline'] = mb_substr($slogan, 0, 160);
            $spec['site'] = $site;
        }
        $spec['pages'] = $this->fillPages($spec['pages'] ?? null);

        return $spec;
    }

    private function fillPages(mixed $pages): mixed
    {
        if (! is_array($pages)) {
            return $pages;
        }
        foreach ($pages as $p => $page) {
            if (! is_array($page) || ! is_array($page['sections'] ?? null)) {
                continue;
            }
            $sections = $page['sections'];
            foreach ($sections as $s => $section) {
                if (! is_array($section) || ! is_string($section['type'] ?? null) || ! is_array($section['props'] ?? null)) {
                    continue;
                }
                $type = SectionType::tryFrom($section['type']);
                if ($type !== null) {
                    $section['props'] = $this->fillProps($type, $section['props']);
                    $sections[$s] = $section;
                }
            }
            $page['sections'] = $sections;
            $pages[$p] = $page;
        }

        return $pages;
    }

    /**
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    private function fillProps(SectionType $type, array $props): array
    {
        $examples = self::examples($type);
        foreach ($props as $name => $value) {
            if (is_string($value) && in_array($value, self::PLACEHOLDERS, true) && is_string($examples[$name] ?? null)) {
                $props[$name] = $examples[$name];
            } elseif ($name === 'items' && is_array($value) && is_array($examples['items'] ?? null) && $this->onlyPlaceholders($value)) {
                $props['items'] = $examples['items'];
            }
        }

        return $props;
    }

    /** @param  array<array-key, mixed>  $items */
    private function onlyPlaceholders(array $items): bool
    {
        foreach ($items as $item) {
            if (! is_array($item)) {
                return false;
            }
            foreach ($item as $value) {
                if (is_string($value) && ! in_array($value, self::PLACEHOLDERS, true) && $value !== 'pagina:contatti') {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    private static function examples(SectionType $type): array
    {
        return match ($type) {
            SectionType::Hero => ['title' => 'Benvenuti', 'subtitle' => 'Un luogo aperto a tutti, dove incontrarsi e partecipare.'],
            SectionType::About => ['title' => 'Chi siamo', 'body' => "Siamo un'associazione nata dall'impegno di persone che condividono passioni e tempo.\n\nQuesto è un testo d'esempio: lo riscrivi con la vostra storia."],
            SectionType::Numbers => ['title' => 'In numeri', 'items' => [['value' => '120', 'label' => 'soci'], ['value' => '25', 'label' => 'eventi all\'anno'], ['value' => '8', 'label' => 'corsi']]],
            SectionType::Quote => ['text' => 'Insieme si fa più strada: una frase d\'esempio da sostituire con le parole di un socio.', 'author' => 'Un socio'],
            SectionType::Faq => ['title' => 'Domande frequenti', 'items' => [['question' => 'Come divento socio?', 'answer' => 'Compili il modulo di adesione: ti rispondiamo appena possibile.'], ['question' => 'Dove vi trovate?', 'answer' => 'Nella pagina Contatti trovi indirizzo e orari.']]],
            SectionType::Contact => ['title' => 'Contatti', 'body' => 'Scrivici o passa a trovarci: siamo felici di conoscerti.', 'hours' => 'Lun-Ven 17-19'],
            SectionType::Support => ['title' => 'Sostienici', 'body' => 'Ogni contributo ci permette di fare di più. Questo è un testo d\'esempio.'],
            SectionType::Community => ['title' => 'Resta in contatto', 'body' => 'Seguici e partecipa alla vita dell\'associazione.', 'items' => [['kind' => 'whatsapp', 'label' => 'Gruppo WhatsApp', 'link' => 'pagina:contatti'], ['kind' => 'newsletter', 'label' => 'Newsletter', 'link' => 'pagina:contatti']]],
            SectionType::Events => ['title' => 'Prossimi eventi', 'intro' => 'Gli appuntamenti in calendario.'],
            SectionType::Courses => ['title' => 'Corsi e attività', 'intro' => 'Cosa puoi fare con noi durante l\'anno.'],
            SectionType::Hours => ['title' => 'Orari', 'items' => [['label' => 'Lunedì - Venerdì', 'hours' => '17:00 - 19:00'], ['label' => 'Sabato', 'hours' => '10:00 - 12:00']]],
            SectionType::Places => ['title' => 'Dove ci trovi', 'body' => 'I nostri spazi.', 'items' => [['name' => 'Sede', 'address' => 'Via Roma 1'], ['name' => 'Sala eventi', 'address' => 'Piazza Centrale 5']]],
            SectionType::Documents => ['title' => 'Documenti', 'body' => 'Statuto, regolamenti e modulistica.', 'items' => [['title' => 'Statuto', 'link' => 'pagina:contatti'], ['title' => 'Regolamento', 'link' => 'pagina:contatti']]],
            SectionType::Join => ['title' => 'Diventa socio', 'body' => 'Associarsi è semplice: compili il modulo e ti accogliamo.', 'label' => 'Associati'],
            SectionType::Sponsors => ['title' => 'Chi ci sostiene', 'items' => [['name' => 'Sponsor d\'esempio'], ['name' => 'Altro sostenitore']]],
            SectionType::Cta => ['title' => 'Vieni a trovarci', 'body' => 'Ti aspettiamo.', 'label' => 'Contattaci'],
            default => [],
        };
    }
}
