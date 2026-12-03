<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Contracts\SiteWriter;
use App\Modules\Sito\Contracts\WriterRequest;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\SpecValidator;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Scrive o riscrive la bozza di un sito con l'AI (saas/docs/SITI.md §3). Ogni chiamata costa una rigenerazione, che si
 * restituisce da sola se l'AI fallisce o produce una specifica non valida. Le sezioni bloccate dal cliente restano com'erano.
 */
final readonly class SiteComposer
{
    public function __construct(private OrgContext $context, private SiteWriter $writer, private AiQuota $quota, private SiteEditor $editor, private ByokSettings $byok) {}

    /**
     * @param  array<string, string>  $brief
     *
     * @throws SiteError
     */
    public function regenerate(Site $site, string $orgName, array $brief = [], ?string $instruction = null): void
    {
        $instruction = $instruction !== null ? trim($instruction) : null;
        if ($instruction !== null && mb_strlen($instruction) > 1000) {
            throw new SiteError('L\'indicazione è troppo lunga: al massimo 1000 caratteri.');
        }
        $current = $this->editor->draft($site, $orgName);

        // Con la chiave propria (add-on gratuito) paga il fornitore dell'associazione: vale il tetto tecnico, non i crediti inclusi.
        $own = $this->byok->writer();
        $writer = $own ?? $this->writer;

        DB::connection($this->context->require()->connection)->transaction(function () use ($site, $orgName, $brief, $instruction, $current, $writer, $own): void {
            if ($own !== null) {
                if (! $this->quota->consumeByok()) {
                    throw new SiteError('Hai raggiunto il limite tecnico di '.AiQuota::BYOK_CAP.' rigenerazioni al mese con la tua chiave: si azzera il mese prossimo.');
                }
            } elseif (! $this->quota->consume()) {
                throw new SiteError('Hai usato tutte le rigenerazioni del mese. Ne arrivano 20 nuove il mese prossimo, oppure puoi aggiungere una ricarica.');
            }
            try {
                $spec = $writer->write(new WriterRequest(Profile::from($site->profile), $orgName, $brief, $instruction, $current));
            } catch (RuntimeException $e) {
                throw new SiteError($own !== null ? $e->getMessage().' Non è stata consumata nessuna rigenerazione.' : 'Non è stato possibile scrivere il sito adesso. Non è stata consumata nessuna rigenerazione: riprova tra poco.');
            }
            $spec = $this->keepLocked($current, $spec);
            $errors = SpecValidator::validate($spec);
            if ($errors !== []) {
                throw new SiteError('La proposta non era valida e non è stata applicata. Non è stata consumata nessuna rigenerazione: riprova.');
            }
            $site->draft_spec = $spec;
            $site->save();
        });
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
