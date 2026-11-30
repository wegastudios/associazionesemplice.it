<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\RegistrationCancellation;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Core\Contracts\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Cancellare una singola iscrizione o prenotazione con la sorte degli incassi (passo R2). Spento con SAAS_REFUNDS. */
final readonly class CancellationsController
{
    public function __construct(
        private RegistrationCancellation $cancellations,
        private SessionService $sessions,
    ) {}

    public function show(Request $request, string $activity, string $person): Response
    {
        return $this->page($request, $activity, $person, null);
    }

    public function showBooking(Request $request, string $booking): Response
    {
        $this->enabled();
        try {
            $b = $this->sessions->booking($booking);
            $activity = $this->sessions->session($b->session_id)->activity_id;
        } catch (ActivityError) {
            abort(404);
        }

        return $this->page($request, $activity, $b->person_id, $b->id);
    }

    public function cancel(Request $request, string $activity, string $person): RedirectResponse
    {
        return $this->run($request, $activity, $person, null);
    }

    public function cancelBooking(Request $request, string $booking): RedirectResponse
    {
        $this->enabled();
        try {
            $b = $this->sessions->booking($booking);
            $activity = $this->sessions->session($b->session_id)->activity_id;
        } catch (ActivityError) {
            abort(404);
        }

        return $this->run($request, $activity, $b->person_id, $b->id);
    }

    private function page(Request $request, string $activity, string $person, ?string $booking): Response
    {
        $this->enabled();
        try {
            $p = $this->cancellations->preview($activity, $person, $booking);
        } catch (ActivityError) {
            abort(404);
        }

        return Inertia::render('Attivita/CancellaIscrizione', [
            'activity' => ['id' => $activity, 'name' => $p['activity']],
            'person' => $p['person'],
            'booking' => $booking,
            'sessionDate' => $p['session_date'] === null ? null : date('d/m/Y', (int) strtotime($p['session_date'])),
            'open' => array_map(static fn (array $o): array => ['date' => date('d/m/Y', (int) strtotime($o['date'])), 'amount' => Money::format($o['cents'])], $p['open']),
            'openTotal' => Money::format($p['open_cents']),
            'favor' => $p['favor_cents'] > 0 ? Money::format($p['favor_cents']) : null,
            'kept' => RegistrationCancellation::keptText($p['kept_count'], $p['kept_cents'], $p['debt_cents'], $p['credit_cents']),
            'canVoid' => $p['can_void'],
            'blockers' => $p['blockers'],
            'needsRefundRight' => ($p['open'] !== [] || $p['favor_cents'] > 0) && ! ($request->user()?->can('accounting.refund') ?? false),
        ]);
    }

    private function run(Request $request, string $activity, string $person, ?string $booking): RedirectResponse
    {
        $this->enabled();
        $data = Input::of($request->validate(['mode' => ['required', Rule::in([RegistrationCancellation::REFUND, RegistrationCancellation::VOID])], 'notify' => ['boolean']]));
        try {
            $p = $this->cancellations->preview($activity, $person, $booking);
            if (($p['open'] !== [] || $p['favor_cents'] > 0) && ! ($request->user()?->can('accounting.refund') ?? false)) {
                throw new ActivityError('Per restituire o annullare gli incassi serve anche il permesso dei rimborsi.');
            }
            $user = $request->user()?->getAuthIdentifier();
            $sum = $this->cancellations->cancel($activity, $person, $booking, Input::string($data, 'mode'), $request->boolean('notify'), is_string($user) ? $user : null);
        } catch (ActivityError|LedgerError $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
        $what = $booking === null ? 'Iscrizione cancellata' : 'Prenotazione cancellata';
        $parts = [];
        if ($sum['refunds'] > 0) {
            $parts[] = 'restituiti '.Money::format($sum['refund_cents']).' in prima nota';
        }
        if ($sum['voided'] > 0) {
            $parts[] = ($sum['voided'] === 1 ? '1 incasso annullato' : $sum['voided'].' incassi annullati');
        }
        if ($sum['favor_cents'] > 0) {
            $parts[] = 'restituiti '.Money::format($sum['favor_cents']).' a favore';
        }

        return redirect('/gestionale/attivita/'.$activity)->with('status', $what.($parts !== [] ? ': '.implode(', ', $parts) : '').'.'.($sum['notified'] ? ' Avviso inviato.' : ''));
    }

    private function enabled(): void
    {
        abort_unless(config('saas.refunds.enabled') === true, 404);
    }
}
