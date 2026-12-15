<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Byok\ByokSiteWriter;
use App\Modules\Sito\Contracts\SiteWriter;
use App\Modules\Sito\Contracts\WriterRequest;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\SpecSanitizer;
use App\Modules\Sito\Spec\SpecValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Scrive o riscrive la bozza di un sito con l'AI (saas/docs/SITI.md §3). Ogni chiamata costa una rigenerazione, che si
 * restituisce da sola se l'AI fallisce o produce una specifica non valida. Le sezioni bloccate dal cliente restano com'erano.
 */
final readonly class SiteComposer
{
    public function __construct(private OrgContext $context, private SiteWriter $writer, private AiQuota $quota, private SiteEditor $editor, private TextGeneration $ai) {}

    /**
     * @param  array<string, string>  $brief
     * @param  array{page: string, section: string}|null  $only  riscrive soltanto questa sezione; il resto della bozza non cambia
     *
     * @throws SiteError
     */
    public function regenerate(Site $site, string $orgName, array $brief = [], ?string $instruction = null, ?array $only = null): void
    {
        $instruction = $instruction !== null ? trim($instruction) : null;
        if ($instruction !== null && mb_strlen($instruction) > 1000) {
            throw new SiteError('L\'indicazione è troppo lunga: al massimo 1000 caratteri.');
        }
        $current = $this->editor->draft($site, $orgName);
        if ($only !== null) {
            $target = $this->section($current, $only['page'], $only['section']);
            if ($target === null) {
                throw new SiteError('Questa sezione non c\'è più: ricarica la pagina.');
            }
            if (($target['locked'] ?? false) === true) {
                throw new SiteError('Questa sezione è bloccata: togli la spunta «Non riscrivere con l\'AI» per riscriverla.');
            }
            $instruction = 'Riscrivi soltanto la sezione «'.$only['section'].'» della pagina «'.$only['page'].'» e lascia uguale tutto il resto.'
                .($instruction !== null && $instruction !== '' ? ' '.$instruction : '');
        }

        // Con la chiave propria (add-on gratuito ai_byok) paga il fornitore dell'associazione: vale il tetto tecnico del
        // livello AI (contato dentro TextGeneration, annullato con la transazione), non i crediti inclusi.
        $own = $this->ai->available() ? new ByokSiteWriter($this->ai) : null;
        $writer = $own ?? $this->writer;

        DB::connection($this->context->require()->connection)->transaction(function () use ($site, $orgName, $brief, $instruction, $current, $writer, $own, $only): void {
            if ($own === null && ! $this->quota->consume()) {
                throw new SiteError('Hai usato tutte le rigenerazioni del mese. Ne arrivano 20 nuove il mese prossimo, oppure puoi aggiungere una ricarica.');
            }
            try {
                $spec = $writer->write(new WriterRequest(Profile::from($site->profile), $orgName, $brief, $instruction, $current));
            } catch (RuntimeException $e) {
                throw new SiteError($own !== null ? $e->getMessage().' Non è stata consumata nessuna rigenerazione.' : 'Non è stato possibile scrivere il sito adesso. Non è stata consumata nessuna rigenerazione: riprova tra poco.');
            }
            // Prima del controllo rigido si sistemano i dettagli (testi troppo lunghi, chiavi in più, link o immagini non ammessi).
            $spec = SpecSanitizer::clean($spec, $current);
            $spec = $only === null ? $this->keepLocked($current, $spec) : $this->onlySection($current, $spec, $only['page'], $only['section']);
            // Il colore del marchio è una scelta dell'ente, non dell'AI: resta com'era.
            $theme = is_array($spec['theme'] ?? null) ? $spec['theme'] : [];
            unset($theme['primary']);
            if (is_array($current['theme'] ?? null) && isset($current['theme']['primary'])) {
                $theme['primary'] = $current['theme']['primary'];
            }
            $spec['theme'] = $theme;
            // Il pulsante WhatsApp e il logo sono scelte dell'ente, non dell'AI: restano com'erano.
            $data = is_array($spec['site'] ?? null) ? $spec['site'] : [];
            unset($data['whatsapp'], $data['logo']);
            if (is_array($current['site'] ?? null) && isset($current['site']['logo'])) {
                $data['logo'] = $current['site']['logo'];
            }
            if (is_array($current['site'] ?? null) && isset($current['site']['whatsapp'])) {
                $data['whatsapp'] = $current['site']['whatsapp'];
            }
            $spec['site'] = $data;
            $errors = SpecValidator::validate($spec);
            if ($errors !== []) {
                // Solo percorsi e tipo di errore: mai testi, nomi o la risposta dell'AI.
                Log::warning('Sito: proposta dell\'AI non valida', ['site' => $site->id, 'errori' => SpecSanitizer::summarize($errors)]);
                throw new SiteError('La proposta non era valida e non è stata applicata. Non è stata consumata nessuna rigenerazione: riprova.');
            }
            $site->draft_spec = $spec;
            $site->save();
        });
    }

    /**
     * @param  array<mixed>  $spec
     * @return array<mixed>|null
     */
    private function section(array $spec, string $page, string $id): ?array
    {
        foreach (is_array($spec['pages'] ?? null) ? $spec['pages'] : [] as $p) {
            if (! is_array($p) || ($p['slug'] ?? null) !== $page) {
                continue;
            }
            foreach (is_array($p['sections'] ?? null) ? $p['sections'] : [] as $section) {
                if (is_array($section) && ($section['id'] ?? null) === $id) {
                    return $section;
                }
            }
        }

        return null;
    }

    /**
     * La bozza di prima con la sola sezione chiesta presa dalla proposta: stessa pagina, stesso identificativo e stesso tipo.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array<string, mixed>
     *
     * @throws SiteError se la proposta non contiene quella sezione (la rigenerazione non si consuma)
     */
    private function onlySection(array $old, array $new, string $page, string $id): array
    {
        $current = $this->section($old, $page, $id);
        $written = $this->section($new, $page, $id);
        if ($current === null || $written === null || ($written['type'] ?? null) !== ($current['type'] ?? null)) {
            throw new SiteError('La proposta non conteneva la sezione e non è stata applicata. Non è stata consumata nessuna rigenerazione: riprova.');
        }
        $pages = is_array($old['pages'] ?? null) ? $old['pages'] : [];
        foreach ($pages as $i => $p) {
            if (! is_array($p) || ($p['slug'] ?? null) !== $page || ! is_array($p['sections'] ?? null)) {
                continue;
            }
            foreach ($p['sections'] as $j => $section) {
                if (is_array($section) && ($section['id'] ?? null) === $id) {
                    $p['sections'][$j] = $written;
                }
            }
            $pages[$i] = $p;
        }
        $old['pages'] = $pages;

        return $old;
    }

    /**
     * Rimette nella nuova specifica le sezioni bloccate dal cliente, com'erano, nella stessa pagina.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array<string, mixed>
     */
    private function keepLocked(array $old, array $new): array
    {
        $pages = is_array($new['pages'] ?? null) ? array_values($new['pages']) : [];
        $oldPages = is_array($old['pages'] ?? null) ? $old['pages'] : [];
        foreach ($oldPages as $oldPage) {
            if (! is_array($oldPage) || ! is_array($oldPage['sections'] ?? null)) {
                continue;
            }
            $locked = [];
            foreach ($oldPage['sections'] as $sec) {
                if (is_array($sec) && ($sec['locked'] ?? false) === true) {
                    $locked[] = $sec;
                }
            }
            if ($locked === []) {
                continue;
            }
            $at = null;
            foreach ($pages as $i => $page) {
                if (is_array($page) && ($page['slug'] ?? null) === ($oldPage['slug'] ?? '')) {
                    $at = $i;
                    break;
                }
            }
            if ($at === null) {
                $pages[] = ['slug' => $oldPage['slug'] ?? '', 'title' => $oldPage['title'] ?? '', 'sections' => $locked];

                continue;
            }
            $page = is_array($pages[$at]) ? $pages[$at] : [];
            $sections = is_array($page['sections'] ?? null) ? array_values($page['sections']) : [];
            foreach ($locked as $keep) {
                $pos = null;
                foreach ($sections as $j => $sec) {
                    if (is_array($sec) && ($sec['id'] ?? null) === ($keep['id'] ?? '')) {
                        $pos = $j;
                        break;
                    }
                }
                if ($pos === null) {
                    $sections[] = $keep;
                } else {
                    $sections[$pos] = $keep;
                }
            }
            $page['sections'] = $sections;
            $pages[$at] = $page;
        }
        $new['pages'] = $pages;

        return $new;
    }
}
