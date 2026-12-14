<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Services\GuestInvites;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Attività → Ospiti da invitare: gli avvisi nati all'ingresso, «Fatto» per toglierli e la soglia di ingressi dell'ente. */
final readonly class GuestInvitesController
{
    public function __construct(private GuestInvites $invites, private OrgSettings $settings) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Attivita/OspitiDaInvitare', [
            'rows' => $this->invites->pending(),
            'limit' => $this->invites->limit(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
            'canSettings' => $request->user()?->can('org.settings') ?? false,
        ]);
    }

    public function done(string $person): RedirectResponse
    {
        $this->invites->done($person);

        return back()->with('status', 'Fatto: l\'avviso è tolto.');
    }

    public function saveLimit(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['limit' => ['required', 'integer', 'min:0', 'max:999']]));
        $limit = Input::raw($data, 'limit');
        $this->settings->set(GuestInvites::LIMIT, is_numeric($limit) ? (int) $limit : 0);

        return back()->with('status', 'Soglia salvata.');
    }
}
