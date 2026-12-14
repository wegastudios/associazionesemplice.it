<?php

declare(strict_types=1);

namespace App\Modules\Soci\Http\Controllers;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Soci\Services\PrivacyNotice;
use Inertia\Inertia;
use Inertia\Response;

/** Soci → Informativa privacy: il modello generato dai dati dell'ente, da leggere e far verificare (sola consultazione). */
final readonly class PrivacyNoticeController
{
    public function __construct(private PrivacyNotice $notice, private Features $features) {}

    public function __invoke(): Response
    {
        abort_unless($this->features->enabled(Feature::PrivacyNotice), 404);

        return Inertia::render('Soci/Informativa', [
            'title' => PrivacyNotice::title(),
            'subtitle' => PrivacyNotice::subtitle(),
            'sections' => $this->notice->sections(now('Europe/Rome')->toDateString()),
            'missing' => $this->notice->missing(),
        ]);
    }
}
