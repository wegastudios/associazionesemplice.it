<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\EntryService;
use App\Modules\Attivita\Services\GuestInvites;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Core\Contracts\Input;
use App\Modules\Risorse\Contracts\ReservationTickets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Ingresso alle date con il biglietto QR: la segreteria legge il codice e registra l'ingresso. */
final readonly class EntryController
{
    public function __construct(private EntryService $entries, private Ledger $ledger, private GuestInvites $invites) {}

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

        $user = $request->user();
        $collect = $user !== null && $user->can('people.edit') && $user->can('courses.manage') && $user->can('accounting.edit') && $user->can('accounting.income');

        return Inertia::render('Attivita/Ingresso', [
            'code' => $code, 'ticket' => $ticket, 'error' => $error,
            'canEdit' => $request->user()?->can('people.edit') === true && $request->user()->can('courses.manage'),
            'canCollect' => $collect,
            'walkIn' => $collect ? ['sessions' => $this->entries->todaySessions(), 'accounts' => $this->ledger->openAccounts()] : null,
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

        $back = to_route('activities.entry', ['codice' => $code])->with('status', $request->boolean('togli') ? 'Ingresso tolto.' : 'Ingresso registrato per '.$t['person'].'.');
        // Ospite non socio da invitare ad associarsi: l'avviso a chi registra l'ingresso (dal plugin, GuestInvite).
        $invite = $request->boolean('togli') || ReservationTickets::looksLike($code) ? null : $this->invites->onEntry($t['activity_id'], $t['person_id']); // le prenotazioni di risorse non contano come partecipazioni da ospite

        return $invite === null ? $back : $back->with('warning', $invite);
    }

    /** Chi si presenta senza prenotare: prenotato se c'è posto, incassa sul conto scelto e registra l'ingresso. */
    public function walkIn(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['session_id' => ['required', 'uuid'], 'person_id' => ['required', 'uuid'], 'account_id' => ['required', 'uuid']]));
        try {
            $user = $request->user()?->getAuthIdentifier();
            $r = $this->entries->walkIn(Input::string($data, 'session_id'), Input::string($data, 'person_id'), Input::string($data, 'account_id'), is_string($user) ? $user : null);
        } catch (ActivityError $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        $back = back()->with('status', 'Ingresso sul posto registrato per '.$r['person'].'.'.($r['receipt'] === null ? '' : ' Ricevuta n. '.$r['receipt'].'.'));
        $invite = $this->invites->onEntry($r['activity_id'], Input::string($data, 'person_id'));

        return $invite === null ? $back : $back->with('warning', $invite);
    }
}
