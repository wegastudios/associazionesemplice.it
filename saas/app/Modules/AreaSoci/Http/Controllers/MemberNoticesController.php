<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CurrentMember;
use App\Modules\AreaSoci\Services\MemberPage;
use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Contracts\MemberNotices;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** La bacheca degli avvisi e, per il referente di un'attività, l'invio agli iscritti. */
final readonly class MemberNoticesController
{
    public function __construct(
        private MemberNotices $notices,
        private CurrentMember $current,
        private MemberPage $memberPage,
    ) {}

    public function index(): Response
    {
        abort_unless($this->notices->enabled(), 404);

        return Inertia::render('AreaSoci/Avvisi', [
            'member' => $this->memberPage->props(),
            'notices' => $this->notices->board($this->current->ids()),
            // Scrive solo chi è entrato, non a nome di un figlio.
            'leading' => $this->notices->leading($this->current->require()['person']),
        ]);
    }

    public function send(Request $request): RedirectResponse
    {
        abort_unless($this->notices->enabled(), 404);
        $data = Input::of($request->validate([
            'activity_id' => ['required', 'uuid'], 'subject' => ['required', 'string', 'max:100'], 'body' => ['required', 'string', 'max:'.MemberNotices::MAX_BODY],
        ], [], ['subject' => 'titolo', 'body' => 'testo']));
        try {
            $sent = $this->notices->sendAsLeader($this->current->require()['person'], (string) Input::optionalString($data, 'activity_id'),
                (string) Input::optionalString($data, 'subject'), (string) Input::optionalString($data, 'body'));
        } catch (BroadcastError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }

        return back()->with('status', $sent === 1 ? 'Avviso inviato a 1 persona.' : "Avviso inviato a {$sent} persone.");
    }
}
