<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Services\CalendarFeed;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Calendario abbonabile: il file per Google/Apple/Outlook (senza accesso, con il codice segreto) e i comandi della segreteria. */
final readonly class CalendarFeedController
{
    public function __construct(private OrgDirectory $directory, private OrgContext $context) {}

    public function feed(string $slug, string $token): Response
    {
        $org = $this->directory->activeBySlug($slug);
        abort_if($org === null, 404);

        return $this->context->run($org['id'], static function () use ($org, $token): Response {
            $feed = app(CalendarFeed::class);
            abort_unless($feed->matches($token), 404);

            return response($feed->ics($org['name']), 200, [
                'Content-Type' => 'text/calendar; charset=utf-8',
                'Content-Disposition' => 'inline; filename="calendario.ics"',
                'Cache-Control' => 'private, max-age=900',
                'X-Robots-Tag' => 'noindex',
            ]);
        });
    }

    public function toggle(Request $request, CalendarFeed $feed): RedirectResponse
    {
        $feed->setEnabled($request->boolean('enabled'));

        return back()->with('success', $request->boolean('enabled') ? 'Collegamento al calendario attivato.' : 'Collegamento al calendario disattivato.');
    }

    public function regenerate(CalendarFeed $feed): RedirectResponse
    {
        $feed->regenerate();

        return back()->with('success', 'Indirizzo del calendario rigenerato: quello vecchio non funziona più.');
    }
}
