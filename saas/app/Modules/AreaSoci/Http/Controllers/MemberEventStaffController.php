<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\EventStaffDenied;
use App\Modules\Attivita\Contracts\EventStaffDesk;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Area soci: «Eventi che gestisci» (dal plugin, area volontari «Ingressi agli eventi»). Il referente e lo staff di un
 * evento con le date vedono i prenotati alle date di oggi e registrano gli ingressi; il referente e chi può incassare sul
 * posto registrano anche l'ingresso di un socio arrivato senza prenotazione. Agisce sempre la persona che è entrata (non
 * la scheda di un minore aperta), e il permesso si ricontrolla a ogni azione: a chi non gestisce l'evento, o con
 * l'interruttore spento, la pagina e le azioni rispondono 404.
 */
final readonly class MemberEventStaffController
{
    public function __construct(
        private EventStaffDesk $desk,
        private CurrentMember $current,
        private MemberPage $memberPage,
    ) {}

    public function index(): Response
    {
        try {
            $desk = $this->desk->desk($this->current->require()['person']);
        } catch (EventStaffDenied) {
            abort(404);
        }

        return Inertia::render('AreaSoci/EventiGestiti', ['member' => $this->memberPage->props(), 'desk' => $desk]);
    }

    public function checkIn(Request $request, string $booking): RedirectResponse
    {
        $undo = $request->boolean('togli');
        $r = $this->attempt(fn (): array => $this->desk->checkIn($this->current->require()['person'], $booking, $undo));
        $back = back()->with('status', $undo ? 'Ingresso tolto per '.$r['person'].'.' : 'Ingresso registrato per '.$r['person'].'.');

        return $r['invite'] === null ? $back : $back->with('warning', $r['invite']);
    }

    public function walkIn(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['session_id' => ['required', 'uuid'], 'person_id' => ['required', 'uuid']], ['person_id.required' => 'Scegli il socio.']));
        $r = $this->attempt(fn (): array => $this->desk->walkIn($this->current->require()['person'], Input::string($data, 'session_id'), Input::string($data, 'person_id')));
        $back = back()->with('status', 'Ingresso sul posto registrato per '.$r['person'].': il contributo resta da incassare in segreteria.');

        return $r['invite'] === null ? $back : $back->with('warning', $r['invite']);
    }

    /**
     * @param  callable(): array{person: string, invite: string|null}  $action
     * @return array{person: string, invite: string|null}
     */
    private function attempt(callable $action): array
    {
        try {
            return $action();
        } catch (EventStaffDenied) {
            abort(404);
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['staff' => $e->getMessage()]);
        }
    }
}
