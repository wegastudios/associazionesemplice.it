<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Http\Controllers;

use App\Modules\Core\Contracts\MailLog;
use Inertia\Inertia;
use Inertia\Response;

/** Gestionale: cosa è partito di recente, a chi e cosa non è arrivato a partire. */
final readonly class SentMailController
{
    public function index(): Response
    {
        return Inertia::render('Comunicazioni/PostaInviata', ['rows' => MailLog::recent(), 'keep' => MailLog::KEEP]);
    }
}
