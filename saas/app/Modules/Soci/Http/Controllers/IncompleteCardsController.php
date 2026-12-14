<?php

declare(strict_types=1);

namespace App\Modules\Soci\Http\Controllers;

use App\Modules\Soci\Services\IncompleteCards;
use Inertia\Inertia;
use Inertia\Response;

/** Soci con la scheda da completare e cosa manca a ciascuno (come la pagina del plugin). */
final readonly class IncompleteCardsController
{
    public function __invoke(IncompleteCards $cards): Response
    {
        return Inertia::render('Soci/DaCompletare', $cards->scan());
    }
}
