<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\PublicRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Attività → Richieste dal sito: le richieste confermate dei non soci da approvare o rifiutare. Con l'interruttore spento 404. */
final readonly class PublicRequestsController
{
    public function __construct(private PublicRequestService $requests) {}

    public function index(Request $request): Response
    {
        abort_unless($this->requests->enabled(), 404);

        return Inertia::render('Attivita/RichiesteDalSito', [
            'rows' => $this->requests->pending(),
            'alert' => $this->requests->queueAlert(),
            'canEdit' => $request->user()?->can('people.edit') ?? false,
        ]);
    }

    public function approve(Request $request, string $publicRequest): RedirectResponse
    {
        abort_unless($this->requests->enabled(), 404);
        $user = $request->user()?->getAuthIdentifier();
        try {
            return back()->with('status', $this->requests->approve($publicRequest, is_string($user) ? $user : null));
        } catch (ActivityError $e) {
            return back()->withErrors(['request' => $e->getMessage()]);
        }
    }

    public function reject(Request $request, string $publicRequest): RedirectResponse
    {
        abort_unless($this->requests->enabled(), 404);
        $user = $request->user()?->getAuthIdentifier();
        try {
            return back()->with('status', $this->requests->reject($publicRequest, is_string($user) ? $user : null));
        } catch (ActivityError $e) {
            return back()->withErrors(['request' => $e->getMessage()]);
        }
    }
}
