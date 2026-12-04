<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\CourseRequests;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Area soci: chiedere l'iscrizione ai corsi per sé e per altre persone (la segreteria approva), ritirarsi da un corso a cui
 * si è stati iscritti da un altro socio, vedere le iscrizioni fatte per altri soci. Chi chiede è il socio entrato.
 */
final readonly class CourseRequestController
{
    public function __construct(
        private CurrentMember $current,
        private MemberPage $memberPage,
        private CourseRequests $courses,
        private Features $features,
    ) {}

    public function index(): Response
    {
        $me = $this->current->require()['person'];

        return Inertia::render('AreaSoci/Corsi', [
            'courses' => $this->courses->courses($me),
            'calendar' => $this->features->enabled(Feature::Shifts),
            'byOthers' => $this->courses->enrolledByOthers($this->current->active()),
            'forOthers' => $this->courses->paidForOthers($me),
            'member' => $this->memberPage->props(),
        ]);
    }

    public function request(Request $request, string $activity): RedirectResponse
    {
        $sel = GroupBookingController::selection($request);
        try {
            $slot = $request->input('slot');
            $n = $this->courses->request($activity, $this->current->require()['person'], $sel, (string) $request->ip(), is_string($slot) && $slot !== '' ? $slot : null);
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['course' => $e->getMessage()]);
        }

        return back()->with('status', $n === 1
            ? 'Richiesta inviata. La segreteria esamina le richieste in ordine di arrivo e ti scrive.'
            : "Richieste inviate per {$n} persone. La segreteria le esamina in ordine di arrivo e ti scrive.");
    }

    /** Corsi con il turno da prenotare (piano turni, PR 6): il turno di una lezione, per sé o per le proprie persone. */
    public function bookSlot(Request $request, string $activity): RedirectResponse
    {
        $data = Input::of($request->validate([
            'person' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'start' => ['nullable', 'date_format:H:i'],
        ]));
        $start = Input::optionalString($data, 'start');
        try {
            $message = $this->courses->bookSlot($activity, $this->current->require()['person'], Input::string($data, 'person'), Input::string($data, 'date'), $start === '' ? null : $start);
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['course' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }

    public function withdraw(string $activity): RedirectResponse
    {
        try {
            $message = $this->courses->withdraw($activity, $this->current->active());
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['course' => $e->getMessage()]);
        }

        return back()->with('status', $message);
    }
}
