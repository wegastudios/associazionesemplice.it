<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\EntryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Ingresso alle date con il biglietto QR: la segreteria legge il codice e registra l'ingresso. */
final readonly class EntryController
{
    public function __construct(private EntryService $entries) {}

    public function show(Request $request): Response
    {
        $code = $request->string('codice')->toString();
        $ticket = null;
        $error = null;
        if (trim($code) !== '') {
            try {
                $ticket = $this->entries->lookup($code);
            } catch (ActivityError $e) {
                $error = $e->getMessage();
            }
        }

        return Inertia::render('Attivita/Ingresso', [
            'code' => $code, 'ticket' => $ticket, 'error' => $error,
            'canEdit' => ($request->user()?->can('people.edit') ?? false) && ($request->user()?->can('courses.manage') ?? false),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $code = $request->string('codice')->toString();
        try {
            $user = $request->user()?->getAuthIdentifier();
            $t = $this->entries->register($code, $request->boolean('togli'), is_string($user) ? $user : null);
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        return to_route('activities.entry', ['codice' => $code])->with('status', $request->boolean('togli') ? 'Ingresso tolto.' : 'Ingresso registrato per '.$t['person'].'.');
    }
}
