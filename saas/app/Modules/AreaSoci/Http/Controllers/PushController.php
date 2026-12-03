<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Push\MemberPush;
use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberAccessError;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Area soci: il socio attiva o toglie le notifiche su questo dispositivo e prova che arrivano. Senza le notifiche accese (gestionale) non esiste: 404. */
final readonly class PushController
{
    public function __construct(private MemberPush $push, private CurrentMember $current) {}

    public function subscribe(Request $request): RedirectResponse
    {
        $this->guard();
        $member = $this->current->require();
        $data = Input::of($request->validate(['endpoint' => ['required', 'string', 'max:600'], 'p256dh' => ['required', 'string', 'max:120'], 'auth' => ['required', 'string', 'max:40']]));
        try {
            $this->push->subscribe($member['person'], [
                'endpoint' => Input::string($data, 'endpoint'), 'p256dh' => Input::string($data, 'p256dh'), 'auth' => Input::string($data, 'auth'),
            ], mb_substr((string) $request->userAgent(), 0, 190), $member['session']);
        } catch (MemberAccessError $e) {
            return back()->withErrors(['push' => $e->getMessage()]);
        }

        return back()->with('status', 'Le notifiche sono attive su questo dispositivo.');
    }

    public function unsubscribe(Request $request): RedirectResponse
    {
        $this->guard();
        $data = Input::of($request->validate(['endpoint' => ['required', 'string', 'max:600']]));
        $this->push->unsubscribe($this->current->require()['person'], Input::string($data, 'endpoint'));

        return back()->with('status', 'Notifiche tolte da questo dispositivo.');
    }

    /** Manda una notifica di prova a tutti i dispositivi di chi è entrato. */
    public function test(): RedirectResponse
    {
        $this->guard();
        $m = $this->current->require();
        $sent = $this->push->notify([$m['person']], $m['org_name'], 'Prova: le notifiche funzionano.', '/area');

        return $sent > 0 ? back()->with('status', 'Notifica di prova inviata.') : back()->withErrors(['push' => 'Nessun dispositivo ha ricevuto la prova: attiva le notifiche su questo telefono e riprova.']);
    }

    private function guard(): void
    {
        if (! $this->push->enabled()) {
            abort(404);
        }
    }
}
