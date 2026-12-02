<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\PublicActivityService;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sezione «Sul sito» della scheda di un'attività (add-on Sito): scelta, descrizione pubblica e locandina. Le rotte
 * passano da `addon:site`: senza l'add-on non esistono.
 */
final readonly class ActivitySiteController
{
    public function __construct(
        private PublicActivityService $site,
        private EncryptedFiles $files,
        private OrgContext $context,
    ) {}

    public function update(Request $request, string $activity): RedirectResponse
    {
        $data = $request->validate([
            'on_site' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:3000'],
            'poster' => ['nullable', 'file'],
            'remove_poster' => ['nullable', 'boolean'],
        ]);

        try {
            $this->site->update($activity, (bool) $data['on_site'], is_string($data['description'] ?? null) ? $data['description'] : null);
            $poster = $request->file('poster');
            if ($poster instanceof UploadedFile) {
                $this->site->setPoster($activity, $poster);
            } elseif (($data['remove_poster'] ?? false) === true || ($data['remove_poster'] ?? null) === '1') {
                $this->site->removePoster($activity);
            }
        } catch (ActivityError $e) {
            return back()->withErrors(['site' => $e->getMessage()]);
        }

        return back()->with('status', 'Sito aggiornato.');
    }

    public function poster(string $activity): StreamedResponse
    {
        try {
            $file = $this->site->posterFile($activity);
        } catch (ActivityError) {
            abort(404);
        }
        abort_if($file === null, 404);

        return $this->files->download($this->context->require()->id, $file);
    }
}
