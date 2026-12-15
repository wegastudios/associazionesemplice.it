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
        $request->validate([
            'on_site' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:3000'],
            'poster' => ['nullable', 'file'],
            'remove_poster' => ['nullable', 'boolean'],
            'site_requests' => ['nullable', 'boolean'],
            'site_approval' => ['nullable', 'boolean'],
            'site_max_seats' => ['nullable', 'integer', 'min:0', 'max:10'],
        ]);
        $description = $request->input('description');
        // Le scelte per i non soci cambiano solo se arrivano (con l'interruttore spento la pagina non le manda).
        $requests = $request->has('site_requests') ? $request->boolean('site_requests') : null;
        $approval = $request->has('site_approval') ? $request->boolean('site_approval') : null;
        $maxSeats = $request->has('site_max_seats') ? $request->integer('site_max_seats') : null;

        try {
            $this->site->update($activity, $request->boolean('on_site'), is_string($description) ? $description : null, $requests, $approval, $maxSeats);
            $poster = $request->file('poster');
            if ($poster instanceof UploadedFile) {
                $this->site->setPoster($activity, $poster);
            } elseif ($request->boolean('remove_poster')) {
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
