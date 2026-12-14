<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\EventStaffService;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Scheda di un evento con le date, riquadro «Gestori dell'evento» (dal plugin, Actions::event_staff_add/cash/remove): la
 * segreteria aggiunge un socio allo staff, gli dà o toglie l'ingresso sul posto, lo toglie. Con l'interruttore spento 404.
 */
final readonly class EventStaffController
{
    public function __construct(private EventStaffService $staff) {}

    public function add(Request $request, string $activity): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['person_id' => ['required', 'uuid'], 'can_cash' => ['nullable', 'boolean']], ['person_id.required' => 'Scegli un socio.']));
        try {
            $this->staff->add($activity, Input::string($data, 'person_id'), $request->boolean('can_cash'));
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['staff' => $e->getMessage()]);
        }

        return back()->with('status', 'Aggiunto allo staff dell\'evento: ora vede i prenotati e registra gli ingressi dall\'area soci.');
    }

    public function cash(Request $request, string $activity, string $person): RedirectResponse
    {
        $this->enabled();
        try {
            $this->staff->setCash($activity, $person, $request->boolean('can_cash'));
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['staff' => $e->getMessage()]);
        }

        return back()->with('status', 'Incasso sul posto aggiornato.');
    }

    public function remove(string $activity, string $person): RedirectResponse
    {
        $this->enabled();
        $this->staff->remove($activity, $person);

        return back()->with('status', 'Tolto dallo staff.');
    }

    private function enabled(): void
    {
        abort_unless($this->staff->enabled(), 404);
    }
}
