<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Contracts\SiteWriter;
use App\Modules\Sito\Contracts\WriterRequest;
use App\Modules\Sito\Spec\ProfileTemplates;

/**
 * Scrittore di prova: nessuna chiamata esterna. Parte dal modello del profilo e applica lo slogan del questionario.
 * È quello di partenza finché il fornitore AI non è scelto.
 */
final readonly class FakeSiteWriter implements SiteWriter
{
    public function write(WriterRequest $request): array
    {
        $spec = $request->current ?? ProfileTemplates::starter($request->profile, $request->orgName);
        $slogan = trim($request->brief['slogan'] ?? '');
        if ($slogan !== '') {
            $site = is_array($spec['site'] ?? null) ? $spec['site'] : [];
            $site['tagline'] = mb_substr($slogan, 0, 160);
            $spec['site'] = $site;
        }

        return $spec;
    }
}
